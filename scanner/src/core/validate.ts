/**
 * The admission decision — docs/device-api.md §6, in order, first failure wins.
 * Pure: no DOM, no Dexie. Lookups are injected through ValidationContext so the
 * same function runs against IndexedDB on the phone and in-memory maps in tests.
 */
import { decodeQr, normalizeShortCode, QR_PREFIX, SHORT_CODE_RE, type DecodedQr } from './qr'
import { isAdmitting, ResultCode, type InputMethod } from './resultCodes'
import type {
  AdmissionState,
  CheckinEvent,
  ConfigAccess,
  ConfigGate,
  ConfigPayload,
  ConfigSeatGroup,
  ConfigTicketType,
  LocalTicket,
} from './types'
import { verifyQr } from './verify'

export interface ValidationLookups {
  ticketById(id: string): Promise<LocalTicket | undefined>
  ticketByShortCode(code: string): Promise<LocalTicket | undefined>
  admissionState(ticketId: string): Promise<AdmissionState | undefined>
}

export interface ValidationContext extends ValidationLookups {
  config: ConfigPayload
  /** current (server-corrected) time, unix ms */
  now: number
  /** lease expiry override (e.g. renewed by a heartbeat); falls back to config.device.lease_expires_at */
  leaseExpiresAt?: number | null
  operatorUserId?: string | null
  newId(): string
  sha256Hex(input: string): Promise<string>
}

/** Raw scanned text (camera/HID) or a ticket picked in manual lookup. */
export type ValidationInput = string | { ticketId: string }

export interface Decision {
  resultCode: ResultCode
  admitted: boolean
  direction: 'in' | 'out'
  /** one-line instruction for the gate staff */
  message: string
  ticketId: string | null
  ticket: LocalTicket | null
  qr: DecodedQr | null
  seatGroup: ConfigSeatGroup | null
  ticketType: ConfigTicketType | null
  scannedGate: ConfigGate | null
  /** primary (else any) gate where this seat group may enter now */
  assignedGate: ConfigGate | null
  authorizedGates: ConfigGate[]
  /** for DUPLICATE: when/where it was first admitted */
  firstAdmitted: { at: number | null; gate: ConfigGate | null; deviceId: string | null; checkinId: string | null } | null
  admission: AdmissionState | null
}

export interface ValidationResult {
  decision: Decision
  /** null only when the device has no event (nothing the server could store) */
  event: CheckinEvent | null
}

export function parseIso(s: string | null | undefined): number | null {
  if (!s) return null
  const t = Date.parse(s)
  return Number.isNaN(t) ? null : t
}

export function accessActiveAt(a: ConfigAccess, now: number): boolean {
  const from = parseIso(a.from)
  const until = parseIso(a.until)
  return (from === null || from <= now) && (until === null || now < until)
}

/** Gates (active, currently in window) where a seat group may enter; primary first. */
export function authorizedGatesFor(config: ConfigPayload, seatGroupId: string | null, now: number): ConfigGate[] {
  if (!seatGroupId) return []
  const rows = config.access
    .filter((a) => a.seat_group_id === seatGroupId && accessActiveAt(a, now))
    .sort((a, b) => Number(b.is_primary) - Number(a.is_primary))
  const out: ConfigGate[] = []
  for (const r of rows) {
    const g = config.gates.find((x) => x.id === r.gate_id)
    if (g && g.status === 'active' && !out.includes(g)) out.push(g)
  }
  return out
}

/** Primary gate of a seat group (for assigned_gate_id): active-now primary, else any authorized, else any primary row. */
export function primaryGateFor(config: ConfigPayload, seatGroupId: string | null, now: number): ConfigGate | null {
  const auth = authorizedGatesFor(config, seatGroupId, now)
  if (auth.length) return auth[0]
  const anyPrimary = config.access.find((a) => a.seat_group_id === seatGroupId && a.is_primary)
  return (anyPrimary && config.gates.find((g) => g.id === anyPrimary.gate_id)) || null
}

export function gateLabel(g: ConfigGate | null): string {
  if (!g) return 'an authorized gate'
  return g.name && g.name !== g.code ? `Gate ${g.code} (${g.name})` : `Gate ${g.code}`
}

export async function validate(
  input: ValidationInput,
  inputMethod: InputMethod,
  ctx: ValidationContext,
): Promise<ValidationResult> {
  const { config, now } = ctx
  const event = config.event
  const scannedGate = config.device.gate_id ? (config.gates.find((g) => g.id === config.device.gate_id) ?? null) : null

  const d: Decision = {
    resultCode: ResultCode.DENIED_UNKNOWN,
    admitted: false,
    direction: scannedGate?.type === 'exit' ? 'out' : 'in',
    message: '',
    ticketId: null,
    ticket: null,
    qr: null,
    seatGroup: null,
    ticketType: null,
    scannedGate,
    assignedGate: null,
    authorizedGates: [],
    firstAdmitted: null,
    admission: null,
  }

  const rawHash = typeof input === 'string' ? await ctx.sha256Hex(input) : null

  const finish = (code: ResultCode, message: string): ValidationResult => {
    d.resultCode = code
    d.admitted = isAdmitting(code)
    d.message = message
    if (!event) return { decision: d, event: null }
    return {
      decision: d,
      event: {
        id: ctx.newId(),
        event_id: event.id,
        ticket_id: d.ticketId,
        raw_code_hash: rawHash,
        input_method: inputMethod,
        direction: d.direction,
        result_code: code,
        seat_group_id: d.seatGroup?.id ?? d.ticket?.seatGroupId ?? d.qr?.seatGroupId ?? null,
        assigned_gate_id: d.assignedGate?.id ?? null,
        scanned_gate_id: config.device.gate_id,
        operator_user_id: ctx.operatorUserId ?? config.device.staff_user_id ?? null,
        override_by: null,
        override_reason: null,
        overrides_checkin_id: null,
        device_scanned_at: now,
        config_version: event.config_version,
      },
    }
  }

  // 1. Lease
  const lease = ctx.leaseExpiresAt ?? parseIso(config.device.lease_expires_at)
  if (lease === null || now > lease) {
    return finish(ResultCode.DENIED_LEASE_EXPIRED, 'Scanning is locked: this phone must reconnect to the server to renew its lease.')
  }

  // 2. Gate
  if (!event || !config.device.gate_id) {
    return finish(ResultCode.DENIED_NO_GATE, 'This phone has no gate assigned. Ask a supervisor to assign it.')
  }
  if (!scannedGate || scannedGate.status !== 'active') {
    return finish(ResultCode.DENIED_GATE_INACTIVE, 'This gate is inactive. Ask a supervisor.')
  }

  // 3. Parse
  let ticket: LocalTicket | undefined
  let qr: DecodedQr | null = null
  if (typeof input !== 'string') {
    ticket = await ctx.ticketById(input.ticketId)
    if (!ticket) return finish(ResultCode.DENIED_UNKNOWN, 'Ticket not found in the downloaded list.')
  } else {
    const raw = input.trim()
    if (raw.startsWith(QR_PREFIX)) {
      qr = decodeQr(raw)
      if (!qr) return finish(ResultCode.DENIED_SIGNATURE, 'Unreadable or damaged ticket QR code.')
      d.qr = qr
      // 4. QR checks
      const v = verifyQr(qr, config.keys)
      if (!v.ok) {
        return finish(ResultCode.DENIED_SIGNATURE, v.reason === 'unknown_kid' ? 'Ticket signed with an unknown key — not genuine.' : 'Ticket signature invalid — not genuine.')
      }
      if (v.key.purpose === 'walkin') {
        const sg = config.seat_groups.find((s) => s.id === qr!.seatGroupId)
        if (!qr.isWalkin || !sg || !sg.allow_walkin) {
          return finish(ResultCode.DENIED_SIGNATURE, 'Walk-in key used for a non walk-in ticket — not genuine.')
        }
      }
      // The signature is verified from here on, so the payload ids are trustworthy.
      d.ticketId = qr.ticketId
      if (qr.eventId !== event.id) return finish(ResultCode.DENIED_WRONG_EVENT, 'This ticket is for a different event.')
      if (qr.expiresAt > 0 && qr.expiresAt * 1000 < now) return finish(ResultCode.DENIED_EXPIRED, 'This ticket has expired.')
      ticket = await ctx.ticketById(qr.ticketId)
    } else {
      const code = normalizeShortCode(raw)
      if (!SHORT_CODE_RE.test(code)) return finish(ResultCode.DENIED_UNKNOWN, 'Not a ticket code.')
      // 5. Short code must be in the local list (Code 128 is unsigned).
      ticket = await ctx.ticketByShortCode(code)
      if (!ticket) return finish(ResultCode.DENIED_UNKNOWN, 'Unknown ticket code — not in the downloaded list.')
    }
  }

  // 6. Local row
  if (ticket) {
    d.ticket = ticket
    d.ticketId = ticket.id
    d.ticketType = config.ticket_types.find((t) => t.id === ticket!.ticketTypeId) ?? null
    if (ticket.status !== 'active') return finish(ResultCode.DENIED_STATUS, `Ticket is ${ticket.status.toUpperCase()}.`)
    if (qr && qr.credentialVersion < ticket.credentialVersion) {
      return finish(ResultCode.DENIED_STATUS, 'This QR was replaced by a newer one (superseded credential).')
    }
  }

  // 7. Seat group: local row, else QR payload
  const seatGroupId = ticket?.seatGroupId ?? qr?.seatGroupId ?? null
  d.seatGroup = config.seat_groups.find((s) => s.id === seatGroupId) ?? null
  d.authorizedGates = authorizedGatesFor(config, seatGroupId, now)
  d.assignedGate = primaryGateFor(config, seatGroupId, now)
  const ticketId = d.ticketId!

  // 8. Exit gate
  if (scannedGate.type === 'exit') {
    d.direction = 'out'
    return finish(ResultCode.EXIT_OK, 'Exit recorded.')
  }

  // 9. Gate access
  if (!d.authorizedGates.some((g) => g.id === scannedGate.id)) {
    const target = d.authorizedGates[0] ?? null
    return finish(
      ResultCode.WRONG_GATE,
      target ? `Please direct the attendee to ${gateLabel(target)}` : 'No gate is open for this seat group right now — call a supervisor.',
    )
  }

  // 10. Duplicate / re-entry
  const adm = (await ctx.admissionState(ticketId)) ?? null
  d.admission = adm
  if (!adm) return finish(ResultCode.VALID, 'Admit.')
  // Ticket type override: false = never re-enter, true = re-enter freely, null = event policy.
  const typeRule = d.ticketType?.reentry_allowed ?? null
  const policy = typeRule === false ? 'none' : typeRule === true ? 'unlimited' : event.reentry_policy
  if (policy === 'unlimited') return finish(ResultCode.REENTRY_OK, 'Re-entry allowed. Admit.')
  if (policy === 'exit_scan_required' && adm.state === 'outside') return finish(ResultCode.REENTRY_OK, 'Re-entry after exit. Admit.')

  const firstGate = adm.firstGateId ? (config.gates.find((g) => g.id === adm.firstGateId) ?? null) : null
  d.firstAdmitted = { at: adm.firstAdmittedAt ?? adm.lastEventAt, gate: firstGate, deviceId: adm.firstDeviceId ?? adm.lastDeviceId, checkinId: adm.firstCheckinId }
  return finish(ResultCode.DUPLICATE, 'Already admitted. Do not admit without a supervisor.')
}

/** After WRONG_GATE or DUPLICATE: a supervisor-authorized admission (PIN already verified by the caller). */
export function buildOverrideEvent(
  previous: CheckinEvent,
  supervisorUserId: string,
  reason: string,
  ctx: { now: number; newId(): string; config: ConfigPayload },
): CheckinEvent {
  if (previous.result_code !== ResultCode.WRONG_GATE && previous.result_code !== ResultCode.DUPLICATE) {
    throw new Error('Overrides are only allowed after WRONG_GATE or DUPLICATE')
  }
  const r = reason.trim()
  if (!r) throw new Error('A reason is required')
  return {
    ...previous,
    id: ctx.newId(),
    direction: 'in',
    result_code: ResultCode.OVERRIDE_ADMITTED,
    override_by: supervisorUserId,
    override_reason: r,
    overrides_checkin_id: previous.id,
    device_scanned_at: ctx.now,
    config_version: ctx.config.event?.config_version ?? previous.config_version,
  }
}

/** New local admission state after an event was recorded on this device. */
export function nextAdmissionState(
  prev: AdmissionState | undefined,
  ev: CheckinEvent,
  deviceId: string | null,
): AdmissionState | undefined {
  if (!ev.ticket_id) return prev
  const admits = isAdmitting(ev.result_code)
  const exits = ev.result_code === ResultCode.EXIT_OK
  if (!admits && !exits) return prev
  if (exits) {
    return prev
      ? { ...prev, state: 'outside', lastEventAt: ev.device_scanned_at, lastDeviceId: deviceId }
      : undefined // never admitted: an exit alone does not create "already admitted" state
  }
  if (prev && prev.firstAdmittedAt !== null) {
    return { ...prev, state: 'inside', lastEventAt: ev.device_scanned_at, lastDeviceId: deviceId, source: 'local' }
  }
  return {
    ticketId: ev.ticket_id,
    state: 'inside',
    firstAdmittedAt: ev.device_scanned_at,
    firstGateId: ev.scanned_gate_id,
    firstDeviceId: deviceId,
    firstCheckinId: ev.id,
    lastEventAt: ev.device_scanned_at,
    lastDeviceId: deviceId,
    source: 'local',
  }
}

/** Merges a server admissions row into local state (latest event wins for in/out). */
export function mergeServerAdmission(
  prev: AdmissionState | undefined,
  row: { ticketId: string; state: 'inside' | 'outside'; lastDeviceId: string | null; lastEventAt: number },
): AdmissionState {
  if (prev && prev.lastEventAt >= row.lastEventAt) return prev
  return {
    ticketId: row.ticketId,
    state: row.state,
    firstAdmittedAt: prev?.firstAdmittedAt ?? null,
    firstGateId: prev?.firstGateId ?? null,
    firstDeviceId: prev?.firstDeviceId ?? row.lastDeviceId,
    firstCheckinId: prev?.firstCheckinId ?? null,
    lastEventAt: row.lastEventAt,
    lastDeviceId: row.lastDeviceId,
    source: prev ? prev.source : 'server',
  }
}
