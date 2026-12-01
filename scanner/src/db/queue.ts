import type { CheckinEvent } from '../core/types'
import { db, type ScannerDB } from './index'

export async function enqueue(ev: CheckinEvent, database: ScannerDB = db): Promise<void> {
  await database.scanQueue.put({ id: ev.id, createdAt: ev.device_scanned_at, payload: ev, attempts: 0 })
}

export async function pendingCount(database: ScannerDB = db): Promise<number> {
  return database.scanQueue.count()
}

export async function nextBatch(limit: number, database: ScannerDB = db): Promise<CheckinEvent[]> {
  const rows = await database.scanQueue.orderBy('createdAt').limit(limit).toArray()
  return rows.map((r) => r.payload)
}

/** Remove only ids the server acknowledged or explicitly rejected. */
export async function removeAcked(acked: string[], rejected: string[], database: ScannerDB = db): Promise<void> {
  const ids = [...acked, ...rejected].map((s) => s.toLowerCase())
  if (ids.length) await database.scanQueue.bulkDelete(ids)
}
