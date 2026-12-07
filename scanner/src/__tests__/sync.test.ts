import { afterEach, describe, expect, it } from 'vitest'
import { base64ToBytes, sha256Hex } from '../core/encoding'
import { ResultCode } from '../core/resultCodes'
import type { CheckinEvent, TicketWireRow } from '../core/types'
import { META, ScannerDB, getMeta } from '../db'
import { PIN_MAX_FAILURES, PinLockedError, ScannerRuntime } from '../state/runtime'
import { canonicalString } from '../sync/api'
import { enroll } from '../sync/enroll'
import { G1, G2, GX, SG_A, TT, makeConfig, signQr, tid } from './helpers/fixtures'
import { createMockServer } from './helpers/mockServer'

const dbs: ScannerDB[] = []
afterEach(async () => {
  for (const d of dbs.splice(0)) await d.delete()
})

function wireRow(i: number, over: Partial<{ status: string; cred: number; code: string; sg: string }> = {}): TicketWireRow {
  return [tid(i), over.code ?? `C${String(i).padStart(9, '0')}`, over.sg ?? SG_A, TT, over.status ?? 'active', over.cred ?? 1, `Attendee ${i}`, '0917***0000', null, false]
}

/** The fixture config moved to the real clock (these tests sync for real): event on now, lease valid. */
function liveConfig() {
  const c = makeConfig()
  const now = Date.now()
  c.server_time_ms = now
  c.device.lease_expires_at = new Date(now + 3600_000).toISOString()
  if (c.event) {
    c.event.starts_at = new Date(now - 3600_000).toISOString()
    c.event.ends_at = new Date(now + 8 * 3600_000).toISOString()
  }
  return c
}

async function enrolledRuntime(name: string, tickets: TicketWireRow[] = [wireRow(1), wireRow(2)]) {
  const database = new ScannerDB(name)
  dbs.push(database)
  const server = createMockServer(liveConfig(), tickets)
  const rt = new ScannerRuntime({ database, fetch: server.fetch, defaultServerUrl: 'http://localhost:8100', autoStartSync: false })
  await rt.load()
  await enroll(rt, { serverUrl: 'http://localhost:8100', code: 'ab12-cd34-ef56' })
  await rt.engine.syncNow()
  return { rt, server, database }
}

describe('enrollment and signed requests', () => {
  it('enrolls, stores a non-extractable key, downloads tickets, and signs requests', async () => {
    const { rt, server, database } = await enrolledRuntime('sync-enroll')
    expect(rt.getState().phase).toBe('enrolled')
    expect(await database.tickets.count()).toBe(2)
    const key = await database.deviceKey.get('device')
    expect(key!.privateKey.extractable).toBe(false)

    const enrollReq = server.state.requests.find((r) => r.path.endsWith('/enroll'))!
    const body = JSON.parse(enrollReq.body!)
    expect(body.code).toBe('AB12CD34EF56')
    expect(body.public_key).toBe(key!.publicKeySpki)

    // Verify one authenticated request exactly like the PHP middleware does.
    const req = server.state.requests.find((r) => r.path.startsWith('/api/device/v1/tickets'))!
    expect(req.path).toBe('/api/device/v1/tickets?limit=20000')
    const canonical = canonicalString(req.method, req.path, req.headers['X-Device-Timestamp'], await sha256Hex(''))
    const ok = await crypto.subtle.verify(
      { name: 'ECDSA', hash: 'SHA-256' },
      key!.publicKey,
      base64ToBytes(req.headers['X-Device-Signature'])! as BufferSource,
      new TextEncoder().encode(canonical),
    )
    expect(ok).toBe(true)
    expect(req.headers.Authorization).toBe('Bearer dev1.secret')
  })

  it('paginates the full download with the keyset cursor', async () => {
    const rows = Array.from({ length: 25 }, (_, i) => wireRow(i + 1))
    const database = new ScannerDB('sync-pages')
    dbs.push(database)
    const server = createMockServer(liveConfig(), rows)
    const rt = new ScannerRuntime({ database, fetch: server.fetch, autoStartSync: false, defaultServerUrl: 'http://x' })
    await rt.load()
    await enroll(rt, { serverUrl: 'http://x', code: 'AB12CD34EF56' })
    // Real page size is 20000; make the mock answer in pages of 10 to exercise the cursor loop.
    const origFetch = server.fetch
    const smallPages: typeof fetch = (u, i) => origFetch(String(u).replace('limit=20000', 'limit=10'), i)
    const rt2 = new ScannerRuntime({ database, fetch: smallPages, autoStartSync: false })
    await rt2.load()
    await rt2.engine.fullDownload()
    expect(await database.tickets.count()).toBe(25)
    expect(rt2.getState().sync.download).toMatchObject({ loaded: 25, pages: 3, done: true })
    const afters = server.state.requests.filter((r) => r.path.includes('limit=10')).map((r) => new URL('http://x' + r.path).searchParams.get('after'))
    expect(afters).toEqual([null, tid(10), tid(20)])
  })
})

describe('durable queue', () => {
  it('survives a DB reopen and is removed only after ack; rejected ids removed; network failure keeps them', async () => {
    const { rt, server, database } = await enrolledRuntime('sync-queue')
    server.state.down = true
    const r1 = await rt.submit(signQr({ ticketId: tid(1) }), 'camera_qr')
    const r2 = await rt.submit('garbage!!', 'hid')
    expect(r1.decision.resultCode).toBe(ResultCode.VALID)
    expect(r2.decision.resultCode).toBe(ResultCode.DENIED_UNKNOWN)
    await rt.engine.syncNow() // server unreachable
    expect(rt.getState().sync.reachable).toBe(false)
    expect(await database.scanQueue.count()).toBe(2)

    database.close()
    const reopened = new ScannerDB('sync-queue')
    dbs.push(reopened)
    expect(await reopened.scanQueue.count()).toBe(2)

    server.state.down = false
    server.state.rejectIds.add(r2.event!.id)
    const rt2 = new ScannerRuntime({ database: reopened, fetch: server.fetch, autoStartSync: false })
    await rt2.load()
    await rt2.engine.syncNow()
    expect(await reopened.scanQueue.count()).toBe(0)
    expect(server.state.received.map((e) => (e as { id: string }).id)).toEqual(expect.arrayContaining([r1.event!.id, r2.event!.id]))
  })

  it('keeps entries the server neither acked nor rejected', async () => {
    const { rt, server, database } = await enrolledRuntime('sync-partial')
    const origFetch = server.fetch
    const dropAll: typeof fetch = async (u, i) => {
      if (String(u).endsWith('/checkins')) return new Response(JSON.stringify({ acked: [], rejected: {} }), { status: 200 })
      return origFetch(u, i)
    }
    const rt2 = new ScannerRuntime({ database, fetch: dropAll, autoStartSync: false })
    await rt2.load()
    await rt.submit(signQr({ ticketId: tid(2) }), 'camera_qr')
    await rt2.engine.upload()
    expect(await database.scanQueue.count()).toBe(1)
  })
})

describe('sync after reconnect', () => {
  it('keeps its data when its key expired and renews it once an admin allows it', async () => {
    const { rt, server } = await enrolledRuntime('sync-key-expired')
    const tickets = await rt.db.tickets.count()
    server.state.keyExpired = true

    await rt.engine.syncNow() // refused: waits instead of wiping
    expect(rt.getState().phase).toBe('enrolled')
    expect(await rt.db.tickets.count()).toBe(tickets)
    expect(rt.getState().sync.lastError).toContain('CREDENTIAL_EXPIRED')

    server.state.renewAllowed = true // "Renew key" pressed in Devices
    await rt.engine.syncNow()
    expect(await getMeta(META.token, null, rt.db)).toBe('dev1.rotated')
    expect(rt.getState().phase).toBe('enrolled')
  })

  it('starts the ticket list over after switching to the backup server', async () => {
    const { rt, server } = await enrolledRuntime('sync-failover')
    server.state.changes.push({ seq: 90, row: wireRow(1) })
    await rt.engine.syncNow()
    expect(await getMeta(META.deltaSeq, 0, rt.db)).toBe(90)

    // The backup's sequence numbers are its own: keeping 90 would hide its first 90 changes.
    await rt.updateServers({ backupServerUrl: 'http://backup.local:8100', useBackup: true })
    const before = server.state.requests.filter((r) => r.path.startsWith('/api/device/v1/tickets?')).length
    await rt.engine.checkCursorScope()
    expect(await getMeta(META.fullDownloadDone, true, rt.db)).toBe(false)
    expect(await getMeta(META.deltaSeq, -1, rt.db)).toBe(0)
    await rt.engine.syncNow() // full download from the backup; the cursor now comes from its own numbers
    expect(server.state.requests.filter((r) => r.path.startsWith('/api/device/v1/tickets?')).length).toBe(before + 1)
    expect(await getMeta(META.fullDownloadDone, false, rt.db)).toBe(true)
  })

  it('a cancellation delivered via ticket-changes makes the next scan DENIED_STATUS', async () => {
    const { rt, server } = await enrolledRuntime('sync-cancel')
    server.state.down = true
    await rt.engine.syncNow()
    server.state.down = false
    server.state.changes.push({ seq: 5, row: wireRow(1, { status: 'cancelled' }) })
    await rt.engine.syncNow()
    expect(await getMeta(META.deltaSeq, 0, rt.db)).toBe(5)
    const r = await rt.submit(signQr({ ticketId: tid(1) }), 'camera_qr')
    expect(r.decision.resultCode).toBe(ResultCode.DENIED_STATUS)
  })

  it('applies config / gate changes signalled by the heartbeat', async () => {
    const { rt, server } = await enrolledRuntime('sync-config')
    expect(rt.getState().config!.device.gate_id).toBe(G1)
    const c = liveConfig()
    c.device.gate_id = G2
    c.event!.config_version = 5
    server.state.config = c
    await rt.engine.syncNow()
    expect(rt.getState().config!.device.gate_id).toBe(G2)
    expect(rt.getState().config!.event!.config_version).toBe(5)
    // A G1-only ticket is now WRONG_GATE at this phone.
    const r = await rt.submit(signQr({ ticketId: tid(1) }), 'camera_qr')
    expect(r.decision.resultCode).toBe(ResultCode.WRONG_GATE)
  })

  it('merges the admissions feed so another device’s admission is a DUPLICATE here', async () => {
    const { rt, server } = await enrolledRuntime('sync-adm')
    server.state.admissions.push([tid(2), 'inside', 'otherdevice', '2026-12-01 07:00:00.000'])
    await rt.engine.syncNow()
    const r = await rt.submit(signQr({ ticketId: tid(2) }), 'camera_qr')
    expect(r.decision.resultCode).toBe(ResultCode.DUPLICATE)
  })

  it('handles force_sync (full re-download + force_sync_done) and rotate_credential', async () => {
    const { rt, server, database } = await enrolledRuntime('sync-force')
    server.state.tickets.push(wireRow(3))
    server.state.heartbeat.force_sync = true
    server.state.heartbeat.rotate_credential = true
    await rt.engine.syncNow()
    expect(await database.tickets.count()).toBe(3)
    expect(rt.getToken()).toBe('dev1.rotated')
    const hb = server.state.requests.filter((r) => r.path.endsWith('/heartbeat')).map((r) => JSON.parse(r.body!))
    expect(hb.some((b) => b.force_sync_done === true)).toBe(true)
    expect(hb[0]).not.toHaveProperty('battery_level') // jsdom has no getBattery → omitted, never invented
  })

  it('CREDENTIAL_INVALID wipes the device and returns to enrollment, keeping the unsynced queue', async () => {
    const { rt, server, database } = await enrolledRuntime('sync-wipe')
    server.state.down = true
    await rt.submit(signQr({ ticketId: tid(1) }), 'camera_qr')
    server.state.down = false
    server.state.authError = { status: 401, code: 'CREDENTIAL_INVALID' }
    await rt.engine.syncNow()
    expect(rt.getState().phase).toBe('unenrolled')
    expect(rt.getState().wipedReason).toBe('CREDENTIAL_INVALID')
    expect(await database.tickets.count()).toBe(0)
    expect(await database.admissions.count()).toBe(0)
    expect(await database.deviceKey.count()).toBe(0)
    expect(await getMeta(META.token, null, database)).toBeNull()
    expect(await getMeta(META.bundle, null, database)).toBeNull()
    expect(await database.scanQueue.count()).toBe(1) // wipe keeps the queue
    expect(rt.getState().sync.pending).toBe(1)

    // Re-enroll: leftover scans are uploaded with the new credential.
    server.state.authError = null
    await enroll(rt, { serverUrl: 'http://localhost:8100', code: 'AB12CD34EF57' })
    await rt.engine.syncNow()
    expect(await database.scanQueue.count()).toBe(0)
  })

  it('DEVICE_SUSPENDED locks scanning but keeps data and queue', async () => {
    const { rt, server, database } = await enrolledRuntime('sync-suspend')
    await rt.submit(signQr({ ticketId: tid(1) }), 'camera_qr')
    server.state.authError = { status: 403, code: 'DEVICE_SUSPENDED' }
    await rt.engine.syncNow()
    expect(rt.getState().suspended).toBe(true)
    expect(rt.getState().phase).toBe('enrolled')
    expect(await database.tickets.count()).toBe(2)
    expect(await database.scanQueue.count()).toBe(1)
  })
})

describe('enrolled before the event exists', () => {
  it('waits without errors, then downloads tickets once assigned to an event', async () => {
    const database = new ScannerDB('sync-waiting')
    dbs.push(database)
    const waiting = liveConfig()
    waiting.event = null
    waiting.device.gate_id = null
    waiting.gates = []
    waiting.seat_groups = []
    waiting.access = []
    const server = createMockServer(waiting, [wireRow(1), wireRow(2)])
    const rt = new ScannerRuntime({ database, fetch: server.fetch, defaultServerUrl: 'http://x', autoStartSync: false })
    await rt.load()
    await enroll(rt, { serverUrl: 'http://x', code: 'AB12CD34EF56' })
    await rt.engine.syncNow()

    expect(rt.getState().phase).toBe('enrolled')
    expect(rt.getState().sync.lastError).toBeNull()
    expect(server.state.requests.some((r) => r.path.includes('/tickets'))).toBe(false)
    expect(await database.tickets.count()).toBe(0)

    // The admin assigns it: the next cycle picks up the event and its tickets.
    server.state.config = liveConfig()
    await rt.engine.syncNow()
    expect(rt.getState().config?.event?.id).toBe(server.state.config.event!.id)
    expect(await database.tickets.count()).toBe(2)
  })
})

describe('supervisor PIN lockout', () => {
  it('locks overrides after repeated wrong PINs and keeps the lock across restarts', async () => {
    const { rt, database, server } = await enrolledRuntime('pin-lockout')
    const previous = {} as CheckinEvent
    for (let i = 1; i < PIN_MAX_FAILURES; i++) {
      expect(await rt.override(previous, 'nobody', '000000', 'test')).toBeNull()
    }
    await expect(rt.override(previous, 'nobody', '000000', 'test')).rejects.toBeInstanceOf(PinLockedError)
    await expect(rt.override(previous, 'nobody', '000000', 'test')).rejects.toThrow(/locked for 1 min/)

    const restarted = new ScannerRuntime({ database, fetch: server.fetch, autoStartSync: false })
    await restarted.load()
    await expect(restarted.override(previous, 'nobody', '000000', 'test')).rejects.toBeInstanceOf(PinLockedError)
    expect((await getMeta<{ lockouts: number }>(META.pinLockout, { lockouts: 0 }, database)).lockouts).toBe(1)
  })
})

describe('group tickets', () => {
  const member = (i: number, leader = false): TicketWireRow => [...wireRow(i), null, 'reg-group-1', leader] as unknown as TicketWireRow

  it('shows the whole group for an ID check and admits only the people chosen', async () => {
    const { rt } = await enrolledRuntime('group-check', [member(1, true), member(2), member(3), wireRow(4)])

    const scanned = await rt.check(signQr({ ticketId: tid(1) }), 'camera_qr')
    const group = await rt.groupCheck(scanned)
    expect(group?.map((m) => m.ticket.id)).toEqual([tid(1), tid(2), tid(3)]) // leader first
    expect(group?.every((m) => m.result.decision.admitted)).toBe(true)
    expect(await rt.db.scanQueue.count()).toBe(0) // nothing recorded before Proceed

    // Proceed with two of the three (one has not arrived yet)
    for (const id of [tid(1), tid(2)]) await rt.submit({ ticketId: id }, 'group_list')
    expect((await rt.db.scanQueue.toArray()).map((q) => q.payload.input_method)).toEqual(['group_list', 'group_list'])

    // Scanning the group ticket again: the latecomer can still enter, the others show as already inside.
    const again = await rt.groupCheck(await rt.check(signQr({ ticketId: tid(1) }), 'camera_qr'))
    expect(again?.map((m) => [m.ticket.id, m.result.decision.resultCode])).toEqual([
      [tid(1), ResultCode.DUPLICATE],
      [tid(2), ResultCode.DUPLICATE],
      [tid(3), ResultCode.VALID],
    ])
  })

  it('records an exit for the whole group when its ticket is scanned at an exit gate', async () => {
    const { rt } = await enrolledRuntime('group-exit', [member(1, true), member(2), member(3)])
    for (const n of [1, 2, 3]) await rt.submit({ ticketId: tid(n) }, 'group_list')

    rt.getState().config!.device.gate_id = GX // the phone now stands at the exit
    const exit = await rt.groupExit(await rt.check(signQr({ ticketId: tid(1) }), 'camera_qr'), 'camera_qr')
    expect(exit?.decision.resultCode).toBe(ResultCode.EXIT_OK)
    expect(exit?.decision.message).toContain('3 people')
    const states = await Promise.all([1, 2, 3].map((n) => rt.db.admissions.get(tid(n))))
    expect(states.map((a) => a?.state)).toEqual(['outside', 'outside', 'outside'])
  })

  it('lets one member out alone when looked up, and takes out the rest of the group with the group QR', async () => {
    const { rt } = await enrolledRuntime('group-exit-one', [member(1, true), member(2), member(3)])
    for (const n of [1, 2]) await rt.submit({ ticketId: tid(n) }, 'group_list') // member 3 never came
    rt.getState().config!.device.gate_id = GX

    // a member looked up by name: only that person leaves
    expect(await rt.groupExit(await rt.check({ ticketId: tid(2) }, 'manual_lookup'), 'manual_lookup')).toBeNull()
    await rt.submit({ ticketId: tid(2) }, 'manual_lookup')
    expect((await rt.db.admissions.get(tid(1)))?.state).toBe('inside')

    // the group QR: the holder leaves, member 2 (already out) is skipped; member 3 is unknown here (maybe admitted on
    // another phone), so an exit is recorded, which changes nothing for someone who never entered
    const exit = await rt.groupExit(await rt.check(signQr({ ticketId: tid(1) }), 'camera_qr'), 'camera_qr')
    expect(exit?.decision.message).toContain('2 people')
    expect((await rt.db.admissions.get(tid(1)))?.state).toBe('outside')
    expect((await rt.db.admissions.get(tid(3)))?.firstAdmittedAt ?? null).toBeNull()

    // the holder's code typed on the scan screen works like the QR
    expect(await rt.groupExit(await rt.check('XYZ', 'manual_code'), 'manual_code')).toBeNull() // unknown code: normal result
  })

  it('takes the whole group out when the holder\'s ticket code is typed at the exit', async () => {
    const { rt } = await enrolledRuntime('group-exit-typed', [member(1, true), member(2), member(3)])
    for (const n of [1, 2, 3]) await rt.submit({ ticketId: tid(n) }, 'group_list')
    rt.getState().config!.device.gate_id = GX
    const exit = await rt.groupExit(await rt.check('C000000001', 'manual_code'), 'manual_code')
    expect(exit?.decision.message).toContain('3 people')
  })

  it('keeps the normal result for individuals and for a group that is fully inside', async () => {
    const { rt } = await enrolledRuntime('group-individual', [member(1, true), member(2), wireRow(4)])
    expect(await rt.groupCheck(await rt.check(signQr({ ticketId: tid(4) }), 'camera_qr'))).toBeNull()

    await rt.submit({ ticketId: tid(1) }, 'group_list')
    await rt.submit({ ticketId: tid(2) }, 'group_list')
    expect(await rt.groupCheck(await rt.check(signQr({ ticketId: tid(1) }), 'camera_qr'))).toBeNull() // → DUPLICATE as usual
  })
})
