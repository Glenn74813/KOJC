import { afterAll, describe, expect, it } from 'vitest'
import { sha256Hex } from '../core/encoding'
import { ResultCode } from '../core/resultCodes'
import type { TicketWireRow } from '../core/types'
import { validate } from '../core/validate'
import { ScannerDB } from '../db'
import { putTickets, rowToTicket } from '../db/tickets'
import { createLookups } from '../state/runtime'
import { makeConfig, NOW, SG_A, TT, signQr, tid } from './helpers/fixtures'

const N = 100_000
const database = new ScannerDB('perf-100k')
afterAll(() => database.delete())

describe('performance', () => {
  it(
    'validates a QR (signature + lookups) against 100,000 local tickets in < 300 ms',
    async () => {
      const chunk = 5000
      for (let i = 0; i < N; i += chunk) {
        const rows: TicketWireRow[] = []
        for (let j = i; j < Math.min(N, i + chunk); j++) {
          rows.push([tid(j), `P${String(j).padStart(9, '0')}`, SG_A, TT, 'active', 1, `Attendee ${j}`, '0917***0000', `hash${j}`, false])
        }
        await putTickets(rows.map((r) => rowToTicket(r, 1)), database)
      }
      expect(await database.tickets.count()).toBe(N)

      const config = makeConfig()
      const lookups = createLookups(database)
      const qr = signQr({ ticketId: tid(77_777) })
      let n = 0
      const ctx = { ...lookups, config, now: NOW, newId: () => `01jemvzz${String(++n).padStart(18, '0')}`, sha256Hex }

      await validate(qr, 'camera_qr', ctx) // warm-up (JIT, key cache)
      const t0 = performance.now()
      const r = await validate(qr, 'camera_qr', ctx)
      const ms = performance.now() - t0
      expect(r.decision.resultCode).toBe(ResultCode.VALID)
      expect(r.decision.ticket?.name).toBe('Attendee 77777')
      expect(ms).toBeLessThan(300)

      const t1 = performance.now()
      const c = await validate('P000099999', 'hid', ctx)
      expect(c.decision.resultCode).toBe(ResultCode.VALID)
      expect(performance.now() - t1).toBeLessThan(300)
      console.info(`validate() QR: ${ms.toFixed(1)} ms with ${N} tickets`)
    },
    240_000,
  )
})
