import { describe, expect, it } from 'vitest'
import vectors from '../core/__fixtures__/qr-vectors.json'
import { binaryToUlid, decodeQr, normalizePairingCode, normalizeShortCode, ulidToBinary } from '../core/qr'
import { verifyQr } from '../core/verify'
import type { ConfigKey } from '../core/types'

// Both kids use the same test key in the vectors: kid 1 = ticket, kid 2 = walk-in.
const keys: ConfigKey[] = [
  { kid: 1, purpose: 'ticket', public_key: vectors.public_key, status: 'active' },
  { kid: 2, purpose: 'walkin', public_key: vectors.public_key, status: 'active' },
]

describe('QR vectors from the PHP backend', () => {
  for (const v of vectors.vectors) {
    it(`${v.name}: ${v.valid ? 'decodes and verifies' : 'is rejected'}`, () => {
      const qr = decodeQr(v.payload)
      expect(qr).not.toBeNull()
      const res = verifyQr(qr!, keys)
      expect(res.ok).toBe(v.valid)
      if (v.valid) {
        expect(qr!.kid).toBe(v.kid)
        expect(qr!.flags).toBe(v.flags)
        expect(qr!.ticketId).toBe(v.ticket_id)
        expect(qr!.eventId).toBe(v.event_id)
        expect(qr!.seatGroupId).toBe(v.seat_group_id)
        expect(qr!.credentialVersion).toBe(v.credential_version)
        expect(qr!.expiresAt).toBe(v.expires_at)
      }
    })
  }

  it('rejects a valid payload when the kid is unknown', () => {
    const qr = decodeQr(vectors.vectors[0].payload)!
    expect(verifyQr(qr, [keys[1]])).toEqual({ ok: false, reason: 'unknown_kid' })
  })

  it('returns null for garbage, wrong prefix, truncated payloads', () => {
    expect(decodeQr('hello')).toBeNull()
    expect(decodeQr('K1.')).toBeNull()
    expect(decodeQr('K1.!!!!')).toBeNull()
    expect(decodeQr(vectors.vectors[0].payload.slice(0, 60))).toBeNull()
  })
})

describe('ULID and code helpers', () => {
  it('round-trips ULIDs as lowercase', () => {
    const id = '01JEMV00000000000000000T01'
    expect(binaryToUlid(ulidToBinary(id))).toBe(id.toLowerCase())
  })
  it('normalizes short and pairing codes (Crockford look-alikes)', () => {
    expect(normalizeShortCode(' ab-cd o1il 23 ')).toBe('ABCD011123')
    expect(normalizePairingCode('ab12-cd34-ef56')).toBe('AB12CD34EF56')
  })
})
