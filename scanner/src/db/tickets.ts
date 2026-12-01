import type { LocalTicket, TicketWireRow } from '../core/types'
import { db, type ScannerDB } from './index'

/** Wire row → stored row. */
export function rowToTicket(r: TicketWireRow, gen: number): LocalTicket {
  const name = r[6] ?? ''
  const t: LocalTicket = {
    id: r[0],
    seatGroupId: r[2],
    ticketTypeId: r[3],
    status: r[4],
    credentialVersion: Number(r[5]) || 0,
    name,
    nameLc: name.toLowerCase(),
    maskedPhone: r[7],
    isWalkin: !!r[9],
    gen,
  }
  // IndexedDB indexes skip undefined keys, so tickets without a code/phone don't collide.
  if (r[1]) t.shortCode = r[1].toUpperCase()
  if (r[8]) t.phoneHash = r[8]
  if (r[10]) t.seat = r[10]
  return t
}

/** bulkPut with a fallback for unique short-code clashes (a code reassigned to another ticket). */
export async function putTickets(rows: LocalTicket[], database: ScannerDB = db): Promise<void> {
  try {
    await database.tickets.bulkPut(rows)
  } catch {
    for (const row of rows) {
      await database.transaction('rw', database.tickets, async () => {
        if (row.shortCode) {
          const clash = await database.tickets.where('shortCode').equals(row.shortCode).first()
          if (clash && clash.id !== row.id) await database.tickets.delete(clash.id)
        }
        await database.tickets.put(row)
      })
    }
  }
}

export async function searchTicketsByName(q: string, limit = 50, database: ScannerDB = db): Promise<LocalTicket[]> {
  const needle = q.trim().toLowerCase()
  if (needle.length < 2) return []
  return database.tickets.filter((t) => t.nameLc.includes(needle)).limit(limit).toArray()
}

export async function searchTicketsByPhoneHash(hash: string, database: ScannerDB = db): Promise<LocalTicket[]> {
  return database.tickets.where('phoneHash').equals(hash).limit(50).toArray()
}
