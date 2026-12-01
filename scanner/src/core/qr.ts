/**
 * QR credential format v1 (mirror of app/app/Services/Credentials/QrCodec.php):
 *   "K1." + base64url( message(57) || ed25519_signature(64) )
 *   message = ver(1) kid(1) flags(1) ticket(16) event(16) seat_group(16) cred_version(u16 BE) expires(u32 BE unix s)
 */
import { base64ToBytes } from './encoding'

export const QR_PREFIX = 'K1.'
export const QR_VERSION = 1
export const FLAG_WALKIN = 0x01
export const MESSAGE_BYTES = 57
export const SIGNATURE_BYTES = 64

export interface DecodedQr {
  kid: number
  flags: number
  isWalkin: boolean
  ticketId: string
  eventId: string
  seatGroupId: string
  credentialVersion: number
  /** unix seconds */
  expiresAt: number
  message: Uint8Array
  signature: Uint8Array
}

const CROCKFORD = '0123456789abcdefghjkmnpqrstvwxyz'
const CROCKFORD_LOOKUP = (() => {
  const t = new Int8Array(128).fill(-1)
  for (let i = 0; i < 32; i++) {
    t[CROCKFORD.charCodeAt(i)] = i
    t[CROCKFORD.toUpperCase().charCodeAt(i)] = i
  }
  return t
})()

/** 16 bytes → 26-char lowercase Crockford ULID. */
export function binaryToUlid(bytes: Uint8Array): string {
  if (bytes.length !== 16) throw new Error('ULID must be 16 bytes')
  let n = 0n
  for (const b of bytes) n = (n << 8n) | BigInt(b)
  let out = ''
  for (let i = 0; i < 26; i++) {
    out = CROCKFORD[Number(n & 31n)] + out
    n >>= 5n
  }
  return out
}

/** 26-char Crockford ULID (any case) → 16 bytes. */
export function ulidToBinary(ulid: string): Uint8Array {
  if (ulid.length !== 26) throw new Error('ULID must be 26 chars')
  let n = 0n
  for (let i = 0; i < 26; i++) {
    const c = ulid.charCodeAt(i)
    const v = c < 128 ? CROCKFORD_LOOKUP[c] : -1
    if (v < 0) throw new Error('Invalid ULID character')
    n = (n << 5n) | BigInt(v)
  }
  if (n >> 128n) throw new Error('ULID overflow')
  const out = new Uint8Array(16)
  for (let i = 15; i >= 0; i--) {
    out[i] = Number(n & 0xffn)
    n >>= 8n
  }
  return out
}

/** Returns null for anything that is not a well-formed K1 payload (wrong prefix, length, version). */
export function decodeQr(payload: string): DecodedQr | null {
  if (!payload.startsWith(QR_PREFIX)) return null
  const raw = base64ToBytes(payload.slice(QR_PREFIX.length).trim())
  if (!raw || raw.length !== MESSAGE_BYTES + SIGNATURE_BYTES) return null
  const message = raw.slice(0, MESSAGE_BYTES)
  if (message[0] !== QR_VERSION) return null
  const view = new DataView(message.buffer, message.byteOffset, message.byteLength)
  const flags = message[2]
  return {
    kid: message[1],
    flags,
    isWalkin: (flags & FLAG_WALKIN) !== 0,
    ticketId: binaryToUlid(message.slice(3, 19)),
    eventId: binaryToUlid(message.slice(19, 35)),
    seatGroupId: binaryToUlid(message.slice(35, 51)),
    credentialVersion: view.getUint16(51, false),
    expiresAt: view.getUint32(53, false),
    message,
    signature: raw.slice(MESSAGE_BYTES),
  }
}

/** Builds the 57-byte message (used by tests and tooling; the phone never signs tickets). */
export function buildQrMessage(f: {
  kid: number
  flags: number
  ticketId: string
  eventId: string
  seatGroupId: string
  credentialVersion: number
  expiresAt: number
}): Uint8Array {
  const m = new Uint8Array(MESSAGE_BYTES)
  m[0] = QR_VERSION
  m[1] = f.kid
  m[2] = f.flags
  m.set(ulidToBinary(f.ticketId), 3)
  m.set(ulidToBinary(f.eventId), 19)
  m.set(ulidToBinary(f.seatGroupId), 35)
  const view = new DataView(m.buffer)
  view.setUint16(51, f.credentialVersion, false)
  view.setUint32(53, f.expiresAt, false)
  return m
}

/** Short code normalization: uppercase, strip spaces/dashes, Crockford aliases O→0, I/L→1. */
export function normalizeShortCode(input: string): string {
  return input
    .trim()
    .toUpperCase()
    .replace(/[\s-]/g, '')
    .replace(/O/g, '0')
    .replace(/[IL]/g, '1')
}

export const SHORT_CODE_RE = /^[0-9A-Z]{10}$/

/** Pairing codes use the same Crockford normalization. */
export function normalizePairingCode(input: string): string {
  return normalizeShortCode(input)
}
