import * as ed from '@noble/ed25519'
import { bytesToBase64, bytesToBase64Url } from '../../core/encoding'
import { buildQrMessage, FLAG_WALKIN, QR_PREFIX } from '../../core/qr'
import type { AdmissionState, ConfigPayload, LocalTicket, ReentryPolicy } from '../../core/types'
import type { ValidationContext } from '../../core/validate'
import { sha256Hex } from '../../core/encoding'
import '../../core/verify' // configures sha512 for noble

export const NOW = Date.parse('2026-12-05T08:00:00Z')

// deterministic ULIDs (26 chars, Crockford)
export const EVENT = '01jemv0000000000000000ev01'
export const OTHER_EVENT = '01jemv0000000000000000ev02'
export const G1 = '01jemv00000000000000000g01'
export const G2 = '01jemv00000000000000000g02'
export const G3 = '01jemv00000000000000000g03'
export const GX = '01jemv00000000000000000gx1' // exit gate
export const GI = '01jemv00000000000000000g1n' // inactive gate
export const SG_A = '01jemv0000000000000000sga1' // G1 only
export const SG_B = '01jemv0000000000000000sgb1' // G1 + G2
export const SG_W = '01jemv0000000000000000sgw1' // walk-in allowed, G1
export const TT = '01jemv0000000000000000tt01'
export const TT_RE = '01jemv0000000000000000tt02'
export const TT_NORE = '01jemv0000000000000000tt03'

export const ticketKey = { secret: ed.utils.randomSecretKey(), kid: 7 }
export const walkinKey = { secret: ed.utils.randomSecretKey(), kid: 8 }
export const rogueKey = { secret: ed.utils.randomSecretKey(), kid: 7 }

const CROCK = '0123456789abcdefghjkmnpqrstvwxyz'
/** Deterministic, unique ticket ULID for n. */
export function tid(n: number): string {
  let s = ''
  for (let i = 0; i < 20; i++) {
    s = CROCK[n % 32] + s
    n = Math.floor(n / 32)
  }
  return '01jemt' + s
}

export function makeConfig(over: Partial<ConfigPayload> & { gateId?: string | null; policy?: ReentryPolicy } = {}): ConfigPayload {
  const { gateId = G1, policy = 'none', ...rest } = over
  return {
    v: 1,
    issued_at: new Date(NOW).toISOString(),
    server_time_ms: NOW,
    device: { id: '01jemv0000000000000000dv01', name: 'Phone A', type: 'scanner', gate_id: gateId, staff_user_id: null, lease_expires_at: new Date(NOW + 3600_000).toISOString() },
    event: {
      id: EVENT,
      name: 'KOJC Test Event',
      status: 'live',
      starts_at: new Date(NOW - 3600_000).toISOString(),
      ends_at: new Date(NOW + 8 * 3600_000).toISOString(),
      reentry_policy: policy,
      duplicate_window_seconds: 3,
      config_version: 4,
      phone_salt: 'salt123',
    },
    gates: [
      { id: G1, code: 'G1', name: 'North Gate', type: 'entry', status: 'active' },
      { id: G2, code: 'G2', name: 'East Gate', type: 'entry', status: 'active' },
      { id: G3, code: 'G3', name: 'South Gate', type: 'entry_exit', status: 'active' },
      { id: GX, code: 'X1', name: 'Exit 1', type: 'exit', status: 'active' },
      { id: GI, code: 'G9', name: 'Closed Gate', type: 'entry', status: 'inactive' },
    ],
    seat_groups: [
      { id: SG_A, code: 'A', name: 'Lower Bowl A', color: '#f00', status: 'active', allow_walkin: false },
      { id: SG_B, code: 'B', name: 'Lower Bowl B', color: '#0f0', status: 'active', allow_walkin: false },
      { id: SG_W, code: 'W', name: 'Walk-in', color: '#00f', status: 'active', allow_walkin: true },
    ],
    access: [
      { seat_group_id: SG_A, gate_id: G1, is_primary: true, from: null, until: null },
      { seat_group_id: SG_B, gate_id: G1, is_primary: true, from: null, until: null },
      { seat_group_id: SG_B, gate_id: G2, is_primary: false, from: null, until: null },
      { seat_group_id: SG_W, gate_id: G1, is_primary: true, from: null, until: null },
    ],
    ticket_types: [
      { id: TT, code: 'GA', name: 'General', is_walkin: false, reentry_allowed: null },
      { id: TT_RE, code: 'VIP', name: 'VIP', is_walkin: false, reentry_allowed: true },
      { id: TT_NORE, code: 'ONCE', name: 'Single entry', is_walkin: false, reentry_allowed: false },
    ],
    keys: [
      { kid: ticketKey.kid, purpose: 'ticket', public_key: bytesToBase64(ed.getPublicKey(ticketKey.secret)), status: 'active' },
      { kid: walkinKey.kid, purpose: 'walkin', public_key: bytesToBase64(ed.getPublicKey(walkinKey.secret)), status: 'active' },
    ],
    supervisors: [],
    ...rest,
  }
}

export function signQr(p: {
  ticketId: string
  eventId?: string
  seatGroupId?: string
  credentialVersion?: number
  expiresAt?: number
  flags?: number
  key?: { secret: Uint8Array; kid: number }
  kid?: number
}): string {
  const key = p.key ?? ticketKey
  const msg = buildQrMessage({
    kid: p.kid ?? key.kid,
    flags: p.flags ?? 0,
    ticketId: p.ticketId,
    eventId: p.eventId ?? EVENT,
    seatGroupId: p.seatGroupId ?? SG_A,
    credentialVersion: p.credentialVersion ?? 1,
    // valid for a day after the fixed test clock or the real one, whichever is later (sync tests run on the real clock)
    expiresAt: p.expiresAt ?? Math.floor(Math.max(NOW, Date.now()) / 1000) + 86400,
  })
  const sig = ed.sign(msg, key.secret)
  const all = new Uint8Array(msg.length + sig.length)
  all.set(msg)
  all.set(sig, msg.length)
  return QR_PREFIX + bytesToBase64Url(all)
}
export { FLAG_WALKIN }

export function ticket(id: string, over: Partial<LocalTicket> = {}): LocalTicket {
  return {
    id,
    shortCode: over.shortCode,
    seatGroupId: SG_A,
    ticketTypeId: TT,
    status: 'active',
    credentialVersion: 1,
    name: 'Juan Dela Cruz',
    nameLc: 'juan dela cruz',
    maskedPhone: '0917***4567',
    isWalkin: false,
    gen: 1,
    ...over,
  }
}

/** In-memory validation context. */
export function memoryCtx(config: ConfigPayload, tickets: LocalTicket[] = [], admissions: AdmissionState[] = [], now = NOW): ValidationContext & { ids: number } {
  const byId = new Map(tickets.map((t) => [t.id, t]))
  const byCode = new Map(tickets.filter((t) => t.shortCode).map((t) => [t.shortCode!, t]))
  const adm = new Map(admissions.map((a) => [a.ticketId, a]))
  let n = 0
  return {
    config,
    now,
    ids: 0,
    ticketById: async (id) => byId.get(id),
    ticketByShortCode: async (c) => byCode.get(c),
    admissionState: async (id) => adm.get(id),
    newId: () => '01jemvzz' + String(++n).padStart(18, '0'),
    sha256Hex,
  }
}
