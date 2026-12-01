import { describe, expect, it } from 'vitest'
import { ResultCode } from '../core/resultCodes'
import type { AdmissionState } from '../core/types'
import { buildOverrideEvent, nextAdmissionState, validate } from '../core/validate'
import { pbkdf2Hex, verifySupervisorPin } from '../core/pin'
import {
  EVENT, FLAG_WALKIN, G1, G2, G3, GI, GX, NOW, OTHER_EVENT, SG_A, SG_B, SG_W, TT_RE, TT_NORE,
  makeConfig, memoryCtx, rogueKey, signQr, ticket, tid, walkinKey,
} from './helpers/fixtures'

const T1 = tid(1)

function admitted(ticketId: string, state: 'inside' | 'outside' = 'inside', gate = G1): AdmissionState {
  return { ticketId, state, firstAdmittedAt: NOW - 600_000, firstGateId: gate, firstDeviceId: 'dev', firstCheckinId: 'c1', lastEventAt: NOW - 60_000, lastDeviceId: 'dev', source: 'local' }
}

describe('validate() — docs/device-api.md §6', () => {
  it('VALID at the correct gate, and builds a CheckinEvent', async () => {
    const ctx = memoryCtx(makeConfig(), [ticket(T1)])
    const { decision, event } = await validate(signQr({ ticketId: T1 }), 'camera_qr', ctx)
    expect(decision.resultCode).toBe(ResultCode.VALID)
    expect(decision.admitted).toBe(true)
    expect(event).toMatchObject({
      event_id: EVENT, ticket_id: T1, input_method: 'camera_qr', direction: 'in', result_code: 'VALID',
      seat_group_id: SG_A, assigned_gate_id: G1, scanned_gate_id: G1, device_scanned_at: NOW, config_version: 4,
      override_by: null,
    })
    expect(event!.raw_code_hash).toMatch(/^[0-9a-f]{64}$/)
    expect(event!.id).toMatch(/^[0-9a-z]{26}$/)
  })

  it('WRONG_GATE for a G1 ticket at G2, with G1 instruction, not admitted', async () => {
    const ctx = memoryCtx(makeConfig({ gateId: G2 }), [ticket(T1)])
    const { decision, event } = await validate(signQr({ ticketId: T1 }), 'camera_qr', ctx)
    expect(decision.resultCode).toBe(ResultCode.WRONG_GATE)
    expect(decision.admitted).toBe(false)
    expect(decision.message).toContain('Please direct the attendee to Gate G1')
    expect(decision.assignedGate?.id).toBe(G1)
    expect(event!.assigned_gate_id).toBe(G1)
    expect(event!.scanned_gate_id).toBe(G2)
    // not counted as admitted
    expect(nextAdmissionState(undefined, event!, 'dev')).toBeUndefined()
  })

  it('seat group with 2 authorized gates is accepted at both', async () => {
    for (const gate of [G1, G2]) {
      const ctx = memoryCtx(makeConfig({ gateId: gate }), [ticket(T1, { seatGroupId: SG_B })])
      const { decision } = await validate(signQr({ ticketId: T1, seatGroupId: SG_B }), 'camera_qr', ctx)
      expect(decision.resultCode).toBe(ResultCode.VALID)
    }
    const ctx = memoryCtx(makeConfig({ gateId: G3 }), [ticket(T1, { seatGroupId: SG_B })])
    expect((await validate(signQr({ ticketId: T1, seatGroupId: SG_B }), 'camera_qr', ctx)).decision.resultCode).toBe(ResultCode.WRONG_GATE)
  })

  it('inactive device gate → DENIED_GATE_INACTIVE; no gate → DENIED_NO_GATE', async () => {
    let ctx = memoryCtx(makeConfig({ gateId: GI }), [ticket(T1)])
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', ctx)).decision.resultCode).toBe(ResultCode.DENIED_GATE_INACTIVE)
    ctx = memoryCtx(makeConfig({ gateId: null }), [ticket(T1)])
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', ctx)).decision.resultCode).toBe(ResultCode.DENIED_NO_GATE)
  })

  it('expired access window (until in the past) → WRONG_GATE; future window too', async () => {
    const base = makeConfig()
    const past = { ...base, access: [{ seat_group_id: SG_A, gate_id: G1, is_primary: true, from: null, until: new Date(NOW - 1000).toISOString() }, { seat_group_id: SG_A, gate_id: G2, is_primary: false, from: null, until: null }] }
    let { decision } = await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(past, [ticket(T1)]))
    expect(decision.resultCode).toBe(ResultCode.WRONG_GATE)
    expect(decision.message).toContain('Gate G2')
    const future = { ...base, access: [{ seat_group_id: SG_A, gate_id: G1, is_primary: true, from: new Date(NOW + 1000).toISOString(), until: null }] }
    ;({ decision } = await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(future, [ticket(T1)])))
    expect(decision.resultCode).toBe(ResultCode.WRONG_GATE)
  })

  it('DUPLICATE under policy none, with first-admitted info', async () => {
    const ctx = memoryCtx(makeConfig({ policy: 'none' }), [ticket(T1)], [admitted(T1)])
    const { decision } = await validate(signQr({ ticketId: T1 }), 'camera_qr', ctx)
    expect(decision.resultCode).toBe(ResultCode.DUPLICATE)
    expect(decision.firstAdmitted).toMatchObject({ at: NOW - 600_000, gate: { id: G1 } })
  })

  it('exit_scan_required: inside → DUPLICATE, after exit → REENTRY_OK', async () => {
    const cfg = makeConfig({ policy: 'exit_scan_required' })
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(cfg, [ticket(T1)], [admitted(T1, 'inside')]))).decision.resultCode).toBe(ResultCode.DUPLICATE)
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(cfg, [ticket(T1)], [admitted(T1, 'outside')]))).decision.resultCode).toBe(ResultCode.REENTRY_OK)
  })

  it('EXIT_OK at an exit gate marks the ticket outside', async () => {
    const ctx = memoryCtx(makeConfig({ gateId: GX, policy: 'exit_scan_required' }), [ticket(T1)], [admitted(T1)])
    const { decision, event } = await validate(signQr({ ticketId: T1 }), 'camera_qr', ctx)
    expect(decision.resultCode).toBe(ResultCode.EXIT_OK)
    expect(event!.direction).toBe('out')
    expect(nextAdmissionState(admitted(T1), event!, 'dev')!.state).toBe('outside')
  })

  it('unlimited policy and reentry_allowed ticket type → REENTRY_OK', async () => {
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(makeConfig({ policy: 'unlimited' }), [ticket(T1)], [admitted(T1)]))).decision.resultCode).toBe(ResultCode.REENTRY_OK)
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(makeConfig({ policy: 'none' }), [ticket(T1, { ticketTypeId: TT_RE })], [admitted(T1)]))).decision.resultCode).toBe(ResultCode.REENTRY_OK)
  })

  it('a ticket type with reentry_allowed=false never re-enters, even under unlimited policy', async () => {
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(makeConfig({ policy: 'unlimited' }), [ticket(T1, { ticketTypeId: TT_NORE })], [admitted(T1)]))).decision.resultCode).toBe(ResultCode.DUPLICATE)
  })

  it('DENIED_STATUS for a cancelled ticket and for a superseded credential_version', async () => {
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(makeConfig(), [ticket(T1, { status: 'cancelled' })]))).decision.resultCode).toBe(ResultCode.DENIED_STATUS)
    const r = await validate(signQr({ ticketId: T1, credentialVersion: 1 }), 'camera_qr', memoryCtx(makeConfig(), [ticket(T1, { credentialVersion: 2 })]))
    expect(r.decision.resultCode).toBe(ResultCode.DENIED_STATUS)
    expect(r.decision.message).toMatch(/superseded/)
    // the reissued QR is fine
    expect((await validate(signQr({ ticketId: T1, credentialVersion: 2 }), 'camera_qr', memoryCtx(makeConfig(), [ticket(T1, { credentialVersion: 2 })]))).decision.resultCode).toBe(ResultCode.VALID)
  })

  it('DENIED_WRONG_EVENT', async () => {
    expect((await validate(signQr({ ticketId: T1, eventId: OTHER_EVENT }), 'camera_qr', memoryCtx(makeConfig(), []))).decision.resultCode).toBe(ResultCode.DENIED_WRONG_EVENT)
  })

  it('DENIED_EXPIRED', async () => {
    expect((await validate(signQr({ ticketId: T1, expiresAt: Math.floor(NOW / 1000) - 1 }), 'camera_qr', memoryCtx(makeConfig(), [ticket(T1)]))).decision.resultCode).toBe(ResultCode.DENIED_EXPIRED)
  })

  describe('DENIED_SIGNATURE', () => {
    it('unknown kid', async () => {
      const r = await validate(signQr({ ticketId: T1, key: { secret: rogueKey.secret, kid: 99 } }), 'camera_qr', memoryCtx(makeConfig(), [ticket(T1)]))
      expect(r.decision.resultCode).toBe(ResultCode.DENIED_SIGNATURE)
      expect(r.event!.ticket_id).toBeNull() // unverified payload ids are not trusted
    })
    it('tampered payload / wrong key with a known kid', async () => {
      expect((await validate(signQr({ ticketId: T1, key: rogueKey }), 'camera_qr', memoryCtx(makeConfig(), [ticket(T1)]))).decision.resultCode).toBe(ResultCode.DENIED_SIGNATURE)
      const good = signQr({ ticketId: T1 })
      const chars = good.split('')
      chars[10] = chars[10] === 'A' ? 'B' : 'A'
      expect((await validate(chars.join(''), 'camera_qr', memoryCtx(makeConfig(), [ticket(T1)]))).decision.resultCode).toBe(ResultCode.DENIED_SIGNATURE)
    })
    it('walk-in key without the walk-in flag, or for a seat group without allow_walkin', async () => {
      expect((await validate(signQr({ ticketId: T1, key: walkinKey, seatGroupId: SG_W, flags: 0 }), 'camera_qr', memoryCtx(makeConfig(), []))).decision.resultCode).toBe(ResultCode.DENIED_SIGNATURE)
      expect((await validate(signQr({ ticketId: T1, key: walkinKey, seatGroupId: SG_A, flags: FLAG_WALKIN }), 'camera_qr', memoryCtx(makeConfig(), []))).decision.resultCode).toBe(ResultCode.DENIED_SIGNATURE)
      expect((await validate(signQr({ ticketId: T1, key: walkinKey, seatGroupId: SG_W, flags: FLAG_WALKIN }), 'camera_qr', memoryCtx(makeConfig(), []))).decision.resultCode).toBe(ResultCode.VALID)
    })
  })

  it('DENIED_UNKNOWN for an unknown short code and for garbage', async () => {
    const ctx = memoryCtx(makeConfig(), [ticket(T1, { shortCode: 'ABCD234567' })])
    expect((await validate('ZZZZ999999', 'hid', ctx)).decision.resultCode).toBe(ResultCode.DENIED_UNKNOWN)
    expect((await validate('hello world!', 'hid', ctx)).decision.resultCode).toBe(ResultCode.DENIED_UNKNOWN)
    expect((await validate('', 'hid', ctx)).decision.resultCode).toBe(ResultCode.DENIED_UNKNOWN)
  })

  it('DENIED_LEASE_EXPIRED blocks everything (checked first)', async () => {
    const cfg = makeConfig()
    cfg.device.lease_expires_at = new Date(NOW - 1).toISOString()
    const r = await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(cfg, [ticket(T1)]))
    expect(r.decision.resultCode).toBe(ResultCode.DENIED_LEASE_EXPIRED)
    // a renewed lease (heartbeat) unlocks it
    const ctx = { ...memoryCtx(cfg, [ticket(T1)]), leaseExpiresAt: NOW + 1000 }
    expect((await validate(signQr({ ticketId: T1 }), 'camera_qr', ctx)).decision.resultCode).toBe(ResultCode.VALID)
  })

  it('Code 128 short-code path (with normalization) goes through the same rules', async () => {
    const ctx = memoryCtx(makeConfig({ gateId: G2 }), [ticket(T1, { shortCode: 'ABCD234567' })])
    const r = await validate('abcd-234567', 'camera_code128', ctx)
    expect(r.decision.resultCode).toBe(ResultCode.WRONG_GATE)
    expect(r.event!.ticket_id).toBe(T1)
    const ok = await validate('ABCD234567', 'camera_code128', memoryCtx(makeConfig(), [ticket(T1, { shortCode: 'ABCD234567' })]))
    expect(ok.decision.resultCode).toBe(ResultCode.VALID)
  })

  it('signed QR not in the local list is accepted using the payload seat group', async () => {
    const T9 = tid(9)
    const r = await validate(signQr({ ticketId: T9, seatGroupId: SG_B }), 'camera_qr', memoryCtx(makeConfig({ gateId: G2 }), []))
    expect(r.decision.resultCode).toBe(ResultCode.VALID)
    expect(r.event!.seat_group_id).toBe(SG_B)
    expect(r.event!.ticket_id).toBe(T9)
  })

  it('manual lookup validates by ticket id', async () => {
    const r = await validate({ ticketId: T1 }, 'manual_lookup', memoryCtx(makeConfig(), [ticket(T1)]))
    expect(r.decision.resultCode).toBe(ResultCode.VALID)
    expect(r.event!.input_method).toBe('manual_lookup')
    expect(r.event!.raw_code_hash).toBeNull()
  })

  it('supervisor override after WRONG_GATE builds OVERRIDE_ADMITTED linked to the original', async () => {
    const cfg = makeConfig({ gateId: G2 })
    const { event } = await validate(signQr({ ticketId: T1 }), 'camera_qr', memoryCtx(cfg, [ticket(T1)]))
    const ov = buildOverrideEvent(event!, '01jemv0000000000000000su01', ' crowd control ', { now: NOW + 5, newId: () => '01jemv0000000000000000ov01', config: cfg })
    expect(ov).toMatchObject({ result_code: 'OVERRIDE_ADMITTED', override_by: '01jemv0000000000000000su01', override_reason: 'crowd control', overrides_checkin_id: event!.id, ticket_id: T1, direction: 'in' })
    expect(() => buildOverrideEvent(event!, 'x', '   ', { now: NOW, newId: () => 'y', config: cfg })).toThrow()
  })

  it('supervisor PIN is verified offline with PBKDF2', async () => {
    const sup = { user_id: 'u', name: 'Sup', pin_salt: 'abc', iterations: 1000, pin_hash: await pbkdf2Hex('4321', 'abc', 1000) }
    expect(await verifySupervisorPin(sup, '4321')).toBe(true)
    expect(await verifySupervisorPin(sup, '1234')).toBe(false)
    // value produced by PHP hash_pbkdf2('sha256', '4321', 'abc', 1000, 64)
    expect(await pbkdf2Hex('4321', 'abc', 1000)).toBe('2fcb4c4519bae6da7c8e13b4a2a5d93f1c756da461fe84d0d893c2fcc44895e8')
  })
})
