/**
 * ScannerRuntime: the one object the UI talks to. Holds the parsed config in
 * memory (so validate() never re-parses JSON), persists scans durably, and owns
 * the sync engine. Sync never blocks scanning: submit() only touches IndexedDB.
 */
import { sha256Hex } from '../core/encoding'
import { newUlid } from '../core/ids'
import { verifySupervisorPin } from '../core/pin'
import { ResultCode, type InputMethod } from '../core/resultCodes'
import type { CheckinEvent, ConfigBundle, ConfigPayload, LocalTicket } from '../core/types'
import { buildOverrideEvent, nextAdmissionState, parseIso, validate, type ValidationInput, type ValidationLookups, type ValidationResult } from '../core/validate'
import { verifyBundleSignature } from '../core/verify'
import { db as defaultDb, getMeta, META, setMeta, wipeDevice, type ScannerDB } from '../db'
import { groupTickets } from '../db/tickets'
import { normalizeShortCode } from '../core/qr'
import { ApiClient } from '../sync/api'
import { getDeviceKey } from '../sync/deviceKey'
import { SyncEngine } from '../sync/engine'
import { DEFAULT_SETTINGS, type Settings } from './settings'

export { APP_VERSION } from './version'

/** Wrong supervisor PINs in a row before the override locks. */
export const PIN_MAX_FAILURES = 5

interface PinLockout {
  failures: number
  lockedUntil: number
  lockouts: number
}

export class PinLockedError extends Error {
  readonly waitMs: number
  constructor(waitMs: number) {
    super(`Too many wrong PINs. Overrides are locked for ${Math.ceil(waitMs / 60_000)} min.`)
    this.name = 'PinLockedError'
    this.waitMs = waitMs
  }
}

export interface SyncStatus {
  /** null = not tried yet */
  reachable: boolean | null
  lastSyncAt: number | null
  lastUploadAt: number | null
  lastError: string | null
  pending: number
  ticketCount: number
  download: { loaded: number; pages: number; done: boolean } | null
  clockWarning: boolean
  syncing: boolean
}

export interface RuntimeState {
  phase: 'loading' | 'unenrolled' | 'enrolled'
  config: ConfigPayload | null
  bundleVerified: boolean
  deviceId: string | null
  deviceUuid: string | null
  serverUrl: string
  backupServerUrl: string
  useBackup: boolean
  settings: Settings
  suspended: boolean
  wipedReason: string | null
  clockOffsetMs: number
  leaseExpiresAt: number | null
  sync: SyncStatus
}

export interface RuntimeOptions {
  database?: ScannerDB
  fetch?: typeof fetch
  defaultServerUrl?: string
  autoStartSync?: boolean
}

const initialSync: SyncStatus = {
  reachable: null,
  lastSyncAt: null,
  lastUploadAt: null,
  lastError: null,
  pending: 0,
  ticketCount: 0,
  download: null,
  clockWarning: false,
  syncing: false,
}

export function createLookups(database: ScannerDB): ValidationLookups {
  return {
    ticketById: (id) => database.tickets.get(id),
    ticketByShortCode: (code) => database.tickets.where('shortCode').equals(normalizeShortCode(code)).first(),
    admissionState: (ticketId) => database.admissions.get(ticketId),
  }
}

/** One person of a scanned group, with the result admitting them now would give. */
export interface GroupMember {
  ticket: LocalTicket
  result: ValidationResult
}

export class ScannerRuntime {
  readonly db: ScannerDB
  readonly api: ApiClient
  readonly engine: SyncEngine
  private state: RuntimeState
  private listeners = new Set<() => void>()
  private token: string | null = null
  private privateKey: CryptoKey | null = null
  private lookups: ValidationLookups
  private autoStartSync: boolean

  constructor(opts: RuntimeOptions = {}) {
    this.db = opts.database ?? defaultDb
    this.autoStartSync = opts.autoStartSync ?? true
    this.lookups = createLookups(this.db)
    this.state = {
      phase: 'loading',
      config: null,
      bundleVerified: false,
      deviceId: null,
      deviceUuid: null,
      serverUrl: opts.defaultServerUrl ?? (typeof window !== 'undefined' ? window.location.origin : 'http://localhost:8100'),
      backupServerUrl: '',
      useBackup: false,
      settings: DEFAULT_SETTINGS,
      suspended: false,
      wipedReason: null,
      clockOffsetMs: 0,
      leaseExpiresAt: null,
      sync: initialSync,
    }
    this.api = new ApiClient({
      baseUrl: () => this.activeServerUrl(),
      token: () => this.token,
      privateKey: () => this.privateKey,
      clockOffsetMs: () => this.state.clockOffsetMs,
      fetch: opts.fetch,
    })
    this.engine = new SyncEngine(this)
  }

  // ---- store ------------------------------------------------------------
  subscribe = (fn: () => void): (() => void) => {
    this.listeners.add(fn)
    return () => this.listeners.delete(fn)
  }
  getState = (): RuntimeState => this.state
  setState(patch: Partial<RuntimeState>): void {
    this.state = { ...this.state, ...patch }
    for (const l of this.listeners) l()
  }
  setSync(patch: Partial<SyncStatus>): void {
    this.setState({ sync: { ...this.state.sync, ...patch } })
  }

  activeServerUrl(): string {
    const s = this.state
    return s.useBackup && s.backupServerUrl ? s.backupServerUrl : s.serverUrl
  }
  /** server-corrected clock */
  now(): number {
    return Date.now() + this.state.clockOffsetMs
  }
  getToken(): string | null {
    return this.token
  }

  // ---- lifecycle --------------------------------------------------------
  async load(): Promise<void> {
    const d = this.db
    const [token, deviceId, deviceUuid, serverUrl, backupServerUrl, useBackup, bundle, bundleVerified, settings, suspended, wipedReason, offset, lease, lastSyncAt, lastUploadAt] =
      await Promise.all([
        getMeta<string | null>(META.token, null, d),
        getMeta<string | null>(META.deviceId, null, d),
        getMeta<string | null>(META.deviceUuid, null, d),
        getMeta<string | null>(META.serverUrl, null, d),
        getMeta<string>(META.backupServerUrl, '', d),
        getMeta<boolean>(META.useBackup, false, d),
        getMeta<ConfigBundle | null>(META.bundle, null, d),
        getMeta<boolean>(META.bundleVerified, false, d),
        getMeta<Partial<Settings>>(META.settings, {}, d),
        getMeta<boolean>(META.suspended, false, d),
        getMeta<string | null>(META.wipedReason, null, d),
        getMeta<number>(META.clockOffsetMs, 0, d),
        getMeta<number | null>(META.leaseExpiresAt, null, d),
        getMeta<number | null>(META.lastSyncAt, null, d),
        getMeta<number | null>(META.lastUploadAt, null, d),
      ])
    let uuid = deviceUuid
    if (!uuid) {
      uuid = crypto.randomUUID()
      await setMeta(META.deviceUuid, uuid, d)
    }
    const key = await getDeviceKey(d)
    this.token = token
    this.privateKey = key?.privateKey ?? null
    const config = bundle ? (JSON.parse(bundle.payload) as ConfigPayload) : null
    const enrolled = !!(token && deviceId && config)
    this.setState({
      phase: enrolled ? 'enrolled' : 'unenrolled',
      config,
      bundleVerified,
      deviceId,
      deviceUuid: uuid,
      serverUrl: serverUrl ?? this.state.serverUrl,
      backupServerUrl,
      useBackup,
      settings: { ...DEFAULT_SETTINGS, ...settings },
      suspended,
      wipedReason,
      clockOffsetMs: offset,
      leaseExpiresAt: lease ?? parseIso(config?.device.lease_expires_at),
      sync: { ...this.state.sync, lastSyncAt, lastUploadAt },
    })
    await this.refreshCounts()
    if (enrolled && this.autoStartSync) this.engine.start()
  }

  async refreshCounts(): Promise<void> {
    const [pending, ticketCount] = await Promise.all([this.db.scanQueue.count(), this.db.tickets.count()])
    this.setSync({ pending, ticketCount })
  }

  // ---- enrollment / credentials ----------------------------------------
  /** Called by enroll(): stores credential + config. */
  async completeEnrollment(p: { deviceId: string; token: string; bundle: ConfigBundle; bundlePublicKey: string | null; serverUrl: string; privateKey: CryptoKey }): Promise<void> {
    await setMeta(META.serverUrl, p.serverUrl, this.db)
    await setMeta(META.token, p.token, this.db)
    await setMeta(META.deviceId, p.deviceId, this.db)
    await setMeta(META.suspended, false, this.db)
    await this.db.meta.delete(META.wipedReason)
    if (p.bundlePublicKey) await setMeta(META.bundlePublicKey, p.bundlePublicKey, this.db)
    this.token = p.token
    this.privateKey = p.privateKey
    this.setState({ serverUrl: p.serverUrl, deviceId: p.deviceId, suspended: false, wipedReason: null })
    await this.applyBundle(p.bundle)
    this.setState({ phase: 'enrolled' })
    if (this.autoStartSync) this.engine.start()
  }

  async setToken(token: string): Promise<void> {
    await setMeta(META.token, token, this.db)
    this.token = token
  }

  /** Verifies (when the bundle key is known) and applies a ConfigBundle. Throws if the signature is bad. */
  async applyBundle(bundle: ConfigBundle, requestMidpoint?: number): Promise<ConfigPayload> {
    const pub = await getMeta<string | null>(META.bundlePublicKey, null, this.db)
    let verified = false
    if (pub) {
      if (!verifyBundleSignature(bundle.payload, bundle.signature, pub)) throw new Error('Config bundle signature is invalid — refusing it.')
      verified = true
    }
    const config = JSON.parse(bundle.payload) as ConfigPayload
    const lease = parseIso(config.device.lease_expires_at)
    await setMeta(META.bundle, bundle, this.db)
    await setMeta(META.bundleVerified, verified, this.db)
    await setMeta(META.leaseExpiresAt, lease, this.db)
    this.setState({ config, bundleVerified: verified, leaseExpiresAt: lease })
    if (requestMidpoint !== undefined && config.server_time_ms) await this.setClockOffset(config.server_time_ms - requestMidpoint)
    return config
  }

  async setClockOffset(offset: number): Promise<void> {
    await setMeta(META.clockOffsetMs, Math.round(offset), this.db)
    this.setState({ clockOffsetMs: Math.round(offset) })
  }

  async setLease(ms: number | null): Promise<void> {
    await setMeta(META.leaseExpiresAt, ms, this.db)
    this.setState({ leaseExpiresAt: ms })
  }

  async setSuspended(v: boolean): Promise<void> {
    if (v === this.state.suspended) return
    await setMeta(META.suspended, v, this.db)
    this.setState({ suspended: v })
  }

  /** CREDENTIAL_INVALID / DEVICE_REVOKED / DEVICE_LOST → wipe and return to enrollment. */
  async wipe(reason: string): Promise<void> {
    this.engine.stop()
    await wipeDevice(reason, this.db)
    this.token = null
    this.privateKey = null
    this.setState({
      phase: 'unenrolled',
      config: null,
      deviceId: null,
      bundleVerified: false,
      suspended: false,
      wipedReason: reason,
      leaseExpiresAt: null,
      sync: { ...initialSync },
    })
    await this.refreshCounts()
  }

  // ---- settings ---------------------------------------------------------
  async updateSettings(patch: Partial<Settings>): Promise<void> {
    const settings = { ...this.state.settings, ...patch }
    await setMeta(META.settings, settings, this.db)
    this.setState({ settings })
  }

  async updateServers(p: { serverUrl?: string; backupServerUrl?: string; useBackup?: boolean }): Promise<void> {
    if (p.serverUrl !== undefined) await setMeta(META.serverUrl, p.serverUrl.trim(), this.db)
    if (p.backupServerUrl !== undefined) await setMeta(META.backupServerUrl, p.backupServerUrl.trim(), this.db)
    if (p.useBackup !== undefined) await setMeta(META.useBackup, p.useBackup, this.db)
    this.setState({
      serverUrl: p.serverUrl?.trim() ?? this.state.serverUrl,
      backupServerUrl: p.backupServerUrl?.trim() ?? this.state.backupServerUrl,
      useBackup: p.useBackup ?? this.state.useBackup,
    })
    this.engine.kick()
  }

  // ---- scanning ---------------------------------------------------------
  /**
   * THE scan pipeline: camera, HID and manual lookup all end up here.
   * Validates locally, then durably records the attempt (queue + admission state).
   */
  async submit(input: ValidationInput, method: InputMethod): Promise<ValidationResult> {
    const result = await this.check(input, method)
    if (result.event) await this.record(result.event)
    return result
  }

  /** Validates without recording anything (used to look at a group before the attendant admits it). */
  async check(input: ValidationInput, method: InputMethod): Promise<ValidationResult> {
    const config = this.state.config
    if (!config || this.state.phase !== 'enrolled') throw new Error('Device is not enrolled')
    const now = this.now()
    return validate(input, method, {
      ...this.lookups,
      config,
      now,
      leaseExpiresAt: this.state.leaseExpiresAt,
      newId: () => newUlid(now),
      sha256Hex: (s) => sha256Hex(s),
    })
  }

  /**
   * A scanned group ticket: everyone in the group with what would happen if each were admitted now, or null when
   * the ticket is not a group's (or nobody in it can be admitted, so the normal result is shown instead).
   */
  async groupCheck(scanned: ValidationResult): Promise<GroupMember[] | null> {
    const t = scanned.decision.ticket
    if (!t?.groupId) return null
    if (!scanned.decision.admitted && scanned.decision.resultCode !== ResultCode.DUPLICATE) return null
    const tickets = await groupTickets(t.groupId, this.db)
    if (tickets.length < 2) return null
    const members: GroupMember[] = []
    for (const ticket of tickets) {
      members.push({ ticket, result: await this.check({ ticketId: ticket.id }, 'group_list') })
    }
    return members.some((m) => m.result.decision.admitted) ? members : null
  }

  /**
   * A group's ticket scanned at an exit: the whole group leaves together, so an exit is recorded for everyone in it
   * (otherwise only the ticket holder would be outside and the rest could not re-enter). Returns the holder's
   * result with the count, or null when the ticket is not a group's.
   */
  async groupExit(scanned: ValidationResult, method: InputMethod): Promise<ValidationResult | null> {
    const t = scanned.decision.ticket
    // Only the group's own QR (the holder's ticket, scanned, read by a reader or its code typed) takes the whole
    // group out. Looking one member up by name, or a member's own ticket, records that person's exit as usual.
    if (!t?.groupId || !t.groupLeader || method === 'manual_lookup' || method === 'group_list') return null
    if (scanned.decision.resultCode !== ResultCode.EXIT_OK) return null
    const tickets = await groupTickets(t.groupId, this.db)
    if (tickets.length < 2) return null
    // Everyone in the group with an active ticket leaves, unless this phone knows they are already outside. Entries
    // made on another phone may not have reached this one yet, so "not known" counts as inside; an exit for someone
    // who never entered changes nothing.
    const leaving: LocalTicket[] = []
    for (const ticket of tickets) {
      const adm = await this.db.admissions.get(ticket.id)
      if (ticket.id === t.id || (ticket.status === 'active' && adm?.state !== 'outside')) leaving.push(ticket)
    }
    let exited = 0
    let holder: ValidationResult | null = null
    for (const ticket of leaving) {
      const r = await this.submit({ ticketId: ticket.id }, 'group_list')
      if (r.decision.resultCode === ResultCode.EXIT_OK) exited++
      if (ticket.id === t.id) holder = r
    }
    const base = holder ?? scanned
    return { ...base, decision: { ...base.decision, message: `Exit recorded for the group: ${exited} ${exited === 1 ? 'person' : 'people'}.` } }
  }

  /**
   * Supervisor override after WRONG_GATE / DUPLICATE. Returns null when the PIN is wrong.
   * After PIN_MAX_FAILURES wrong PINs in a row the override is locked (1 min, doubling, max 15 min; kept across
   * restarts) and this throws PinLockedError, so the PIN cannot be guessed at the gate.
   */
  async override(previous: CheckinEvent, supervisorUserId: string, pin: string, reason: string): Promise<CheckinEvent | null> {
    const config = this.state.config
    if (!config) throw new Error('Device is not enrolled')
    const lock = await getMeta<PinLockout>(META.pinLockout, { failures: 0, lockedUntil: 0, lockouts: 0 }, this.db)
    const wait = lock.lockedUntil - Date.now()
    if (wait > 0) throw new PinLockedError(wait)
    const sup = config.supervisors.find((s) => s.user_id === supervisorUserId)
    if (!sup || !(await verifySupervisorPin(sup, pin))) {
      const failures = lock.failures + 1
      if (failures >= PIN_MAX_FAILURES) {
        const ms = Math.min(60_000 * 2 ** lock.lockouts, 15 * 60_000)
        await setMeta(META.pinLockout, { failures: 0, lockedUntil: Date.now() + ms, lockouts: lock.lockouts + 1 }, this.db)
        throw new PinLockedError(ms)
      }
      await setMeta(META.pinLockout, { ...lock, failures }, this.db)
      return null
    }
    await setMeta(META.pinLockout, { failures: 0, lockedUntil: 0, lockouts: 0 }, this.db)
    const now = this.now()
    const ev = buildOverrideEvent(previous, sup.user_id, reason, { now, newId: () => newUlid(now), config })
    await this.record(ev)
    return ev
  }

  private async record(ev: CheckinEvent): Promise<void> {
    const d = this.db
    await d.transaction('rw', [d.scanQueue, d.admissions], async () => {
      await d.scanQueue.put({ id: ev.id, createdAt: ev.device_scanned_at, payload: ev, attempts: 0 })
      if (ev.ticket_id) {
        const prev = await d.admissions.get(ev.ticket_id)
        const next = nextAdmissionState(prev, ev, this.state.deviceId)
        if (next && next !== prev) await d.admissions.put(next)
      }
    })
    this.setSync({ pending: this.state.sync.pending + 1 })
    this.engine.kickUpload()
  }
}

let defaultRuntime: ScannerRuntime | null = null
export function getRuntime(): ScannerRuntime {
  if (!defaultRuntime) defaultRuntime = new ScannerRuntime()
  return defaultRuntime
}
