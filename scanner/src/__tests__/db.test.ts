import { afterEach, describe, expect, it } from 'vitest'
import { META, ScannerDB, getMeta, setMeta, wipeDevice } from '../db'
import { enqueue, nextBatch, removeAcked } from '../db/queue'
import { putTickets, rowToTicket } from '../db/tickets'
import type { CheckinEvent, TicketWireRow } from '../core/types'

let database: ScannerDB

afterEach(async () => {
  await database.delete()
})

function ev(id: string, at: number): CheckinEvent {
  return {
    id, event_id: 'e', ticket_id: null, raw_code_hash: null, input_method: 'hid', direction: 'in', result_code: 'DENIED_UNKNOWN',
    seat_group_id: null, assigned_gate_id: null, scanned_gate_id: null, operator_user_id: null, override_by: null,
    override_reason: null, overrides_checkin_id: null, device_scanned_at: at, config_version: 1,
  }
}

describe('offline storage (IndexedDB via Dexie)', () => {
  it('stores and reads metadata', async () => {
    database = new ScannerDB('test-meta')
    expect(await getMeta('enrolled', false, database)).toBe(false)
    await setMeta('enrolled', true, database)
    expect(await getMeta('enrolled', false, database)).toBe(true)
  })

  it('keeps queued scans after the database is reopened, in order, until acked', async () => {
    database = new ScannerDB('test-queue')
    await enqueue(ev('01jabcdefghjkmnpqrstvwxyz1', 2), database)
    await enqueue(ev('01jabcdefghjkmnpqrstvwxyz0', 1), database)
    database.close()

    database = new ScannerDB('test-queue')
    expect((await nextBatch(10, database)).map((e) => e.id)).toEqual(['01jabcdefghjkmnpqrstvwxyz0', '01jabcdefghjkmnpqrstvwxyz1'])
    await removeAcked(['01JABCDEFGHJKMNPQRSTVWXYZ0'], [], database)
    expect(await database.scanQueue.count()).toBe(1)
  })

  it('rejects two tickets with the same short code', async () => {
    database = new ScannerDB('test-unique')
    await database.tickets.add(rowToTicket(['a', 'ABC1234567', null, null, 'active', 1, 'A', null, null, false], 1))
    await expect(database.tickets.add(rowToTicket(['b', 'ABC1234567', null, null, 'active', 1, 'B', null, null, false], 1))).rejects.toThrow()
  })

  it('putTickets resolves a short code moved to another ticket', async () => {
    database = new ScannerDB('test-move')
    await putTickets([rowToTicket(['a', 'ABC1234567', null, null, 'active', 1, 'A', null, null, false], 1)], database)
    await putTickets([rowToTicket(['b', 'ABC1234567', null, null, 'active', 1, 'B', null, null, false], 1)], database)
    expect((await database.tickets.where('shortCode').equals('ABC1234567').first())!.id).toBe('b')
  })

  it('tickets without short code or phone hash do not collide', async () => {
    database = new ScannerDB('test-nulls')
    await putTickets([rowToTicket(['a', null, null, null, 'active', 1, 'A', null, null, false], 1), rowToTicket(['b', null, null, null, 'active', 1, 'B', null, null, false], 1)], database)
    expect(await database.tickets.count()).toBe(2)
  })

  it('wipe keeps the queue (and device uuid/settings) but erases everything else', async () => {
    database = new ScannerDB('test-wipe')
    await enqueue(ev('01jabcdefghjkmnpqrstvwxyz0', 1), database)
    await putTickets([rowToTicket(['a', 'ABC1234567', null, null, 'active', 1, 'A', null, null, false], 1)], database)
    await database.admissions.put({ ticketId: 'a', state: 'inside', firstAdmittedAt: 1, firstGateId: null, firstDeviceId: null, firstCheckinId: null, lastEventAt: 1, lastDeviceId: null, source: 'local' })
    await setMeta(META.token, 't', database)
    await setMeta(META.deviceUuid, 'uuid', database)
    await setMeta(META.settings, { sound: false }, database)
    await wipeDevice('DEVICE_LOST', database)
    expect(await database.scanQueue.count()).toBe(1)
    expect(await database.tickets.count()).toBe(0)
    expect(await database.admissions.count()).toBe(0)
    expect(await getMeta(META.token, null, database)).toBeNull()
    expect(await getMeta(META.deviceUuid, null, database)).toBe('uuid')
    expect(await getMeta(META.settings, null, database)).toEqual({ sound: false })
    expect(await getMeta(META.wipedReason, null, database)).toBe('DEVICE_LOST')
  })
})

describe('seat numbers', () => {
  it('keeps the seat of a numbered zone and leaves free seating without one', () => {
    database = new ScannerDB('seat-mapping')
    const base = ['t1', 'ABC', 'sg', 'tt', 'active', 1, 'Ana Reyes', null, null, false] as const
    expect(rowToTicket([...base, 'GA-01234'] as unknown as TicketWireRow, 1).seat).toBe('GA-01234')
    expect(rowToTicket([...base, null] as unknown as TicketWireRow, 1).seat).toBeUndefined()
    // rows from a server that does not send seats yet
    expect(rowToTicket([...base] as unknown as TicketWireRow, 1).seat).toBeUndefined()
  })
})
