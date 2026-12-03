/**
 * Background sync with the on-site server. Every step is best-effort: failures
 * are recorded in status and retried with backoff; scanning never waits on it.
 */
import type { ConfigBundle, TicketWireRow } from '../core/types'
import { mergeServerAdmission } from '../core/validate'
import { getMeta, META, setMeta } from '../db'
import { nextBatch, removeAcked } from '../db/queue'
import { putTickets, rowToTicket } from '../db/tickets'
import type { ScannerRuntime } from '../state/runtime'
import { APP_VERSION } from '../state/version'
import { ApiError, NetworkError, WIPE_CODES } from './api'

export const TICKET_PAGE_SIZE = 20000
export const UPLOAD_BATCH = 500
const PUT_CHUNK = 5000
const HEARTBEAT_MS = 30_000
const PULL_MS = 15_000
const UPLOAD_MS = 5_000
const MAX_BACKOFF_MS = 60_000

interface TicketsPage {
  rows: TicketWireRow[]
  next_cursor: string | null
  max_seq: number
  columns?: string[]
}
interface ChangesPage {
  rows: TicketWireRow[]
  max_seq: number
  has_more: boolean
  columns?: string[]
}
interface AdmissionsPage {
  rows: [string, 'inside' | 'outside', string | null, string | null][]
  cursor: string | null
}
export interface HeartbeatResponse {
  server_time_ms: number
  config_version: number | null
  gate_id: string | null
  event_id: string | null
  force_sync: boolean
  rotate_credential: boolean
  lease_expires_at: string | null
}

const WIRE_COLUMNS = ['id', 'short_code', 'seat_group_id', 'ticket_type_id', 'status', 'credential_version', 'name', 'masked_phone', 'phone_hash', 'is_walkin', 'seat', 'group_id', 'group_leader']

/** Re-orders rows if the server ever sends columns in a different order. */
function normalizeRows(rows: TicketWireRow[], columns?: string[]): TicketWireRow[] {
  if (!columns?.length || columns.join() === WIRE_COLUMNS.join()) return rows
  const idx = WIRE_COLUMNS.map((c) => columns.indexOf(c))
  return rows.map((r) => idx.map((i) => (i < 0 ? null : r[i])) as unknown as TicketWireRow)
}

/** Server timestamps without a zone are UTC (MySQL datetime). */
export function parseServerTime(s: string | null): number | null {
  if (!s) return null
  const iso = /[zZ]|[+-]\d\d:?\d\d$/.test(s) ? s.replace(' ', 'T') : s.replace(' ', 'T') + 'Z'
  const t = Date.parse(iso)
  return Number.isNaN(t) ? null : t
}

async function battery(): Promise<{ battery_level?: number; battery_charging?: boolean }> {
  const nav = (typeof navigator !== 'undefined' ? navigator : undefined) as
    | (Navigator & { getBattery?: () => Promise<{ level: number; charging: boolean }> })
    | undefined
  if (!nav?.getBattery) return {} // not exposed (e.g. iOS Safari, Firefox): omit, never invent
  try {
    const b = await nav.getBattery()
    return { battery_level: Math.round(b.level * 100), battery_charging: b.charging }
  } catch {
    return {}
  }
}

export class SyncEngine {
  private rt: ScannerRuntime
  private running = false
  private timer: ReturnType<typeof setTimeout> | null = null
  private busy: Promise<void> | null = null
  private backoffMs = 0
  private lastPull = 0
  private lastHeartbeat = 0
  private forceSyncPending = false
  private uploadKick = false

  constructor(rt: ScannerRuntime) {
    this.rt = rt
  }

  start(): void {
    if (this.running) return
    this.running = true
    this.schedule(0)
  }
  stop(): void {
    this.running = false
    if (this.timer) clearTimeout(this.timer)
    this.timer = null
  }
  /** Run a cycle soon (e.g. server URL changed). */
  kick(): void {
    this.lastPull = 0
    this.lastHeartbeat = 0
    this.backoffMs = 0
    if (this.running) this.schedule(0)
  }
  /** A scan was queued: upload soon without waiting for the full cycle. */
  kickUpload(): void {
    this.uploadKick = true
    if (this.running && !this.busy) this.schedule(300)
  }

  private schedule(ms: number): void {
    if (!this.running) return
    if (this.timer) clearTimeout(this.timer)
    this.timer = setTimeout(() => void this.tick(), ms)
  }

  private async tick(): Promise<void> {
    if (!this.running) return
    await this.runExclusive(() => this.cycle(false))
    if (this.running) this.schedule(this.backoffMs || UPLOAD_MS)
  }

  /** Serializes all sync work so two cycles never overlap. */
  async runExclusive(fn: () => Promise<void>): Promise<void> {
    while (this.busy) await this.busy
    const p = fn().finally(() => {
      this.busy = null
    })
    this.busy = p
    return p
  }

  /** One sync cycle. `full` forces heartbeat + pulls regardless of timers. */
  async cycle(full: boolean): Promise<void> {
    if (this.rt.getState().phase !== 'enrolled') return
    const now = Date.now()
    this.rt.setSync({ syncing: true })
    try {
      const waiting = !this.rt.getState().config?.event
      // A phone enrolled ahead of the event checks every cycle so it starts soon after it is assigned.
      if (full || waiting || now - this.lastHeartbeat >= HEARTBEAT_MS) {
        await this.heartbeat()
        this.lastHeartbeat = now
      }
      if (this.rt.getState().phase !== 'enrolled') return
      if (!this.rt.getState().config?.event) {
        // Not assigned to an event yet: nothing to download or upload.
        this.backoffMs = 0
        this.rt.setSync({ reachable: true, lastError: null })
        return
      }
      await this.checkCursorScope()
      if (!(await getMeta(META.fullDownloadDone, false, this.rt.db)) || this.forceSyncPending) {
        await this.fullDownload()
        if (this.forceSyncPending) {
          this.forceSyncPending = false
          await this.heartbeat(true)
        }
      }
      await this.upload()
      this.uploadKick = false
      if (full || now - this.lastPull >= PULL_MS) {
        await this.pullDeltas()
        await this.pullAdmissions()
        this.lastPull = now
      }
      const t = Date.now()
      await setMeta(META.lastSyncAt, t, this.rt.db)
      this.backoffMs = 0
      this.rt.setSync({ reachable: true, lastSyncAt: t, lastError: null })
    } catch (e) {
      await this.handleError(e)
    } finally {
      this.rt.setSync({ syncing: false })
      await this.rt.refreshCounts()
    }
  }

  /** Public entry for tests and the "Sync now" button. */
  syncNow(): Promise<void> {
    return this.runExclusive(() => this.cycle(true))
  }

  /** "Force re-sync" button: full re-download of tickets + config. */
  forceResync(): Promise<void> {
    return this.runExclusive(async () => {
      try {
        await this.refreshConfig()
        await this.fullDownload()
        await this.rt.refreshCounts()
      } catch (e) {
        await this.handleError(e)
      }
    })
  }

  async handleError(e: unknown): Promise<void> {
    if (e instanceof ApiError) {
      this.rt.setSync({ reachable: true, lastError: `${e.code}: ${e.message}` })
      if (WIPE_CODES.includes(e.code)) {
        await this.rt.wipe(e.code)
        return
      }
      if (e.code === 'CREDENTIAL_EXPIRED' && (await this.renewExpiredKey())) {
        this.backoffMs = 0
        this.rt.setSync({ lastError: null })
        this.kick()
        return
      }
      if (e.code === 'DEVICE_SUSPENDED') {
        await this.rt.setSuspended(true)
      } else if (e.code === 'SIGNATURE_STALE') {
        this.rt.setSync({ clockWarning: true })
        if (e.serverDateMs) await this.rt.setClockOffset(e.serverDateMs - Date.now())
      }
    } else {
      const msg = e instanceof NetworkError ? `Server unreachable: ${e.message}` : e instanceof Error ? e.message : String(e)
      this.rt.setSync({ reachable: e instanceof NetworkError ? false : this.rt.getState().sync.reachable, lastError: msg })
    }
    this.backoffMs = Math.min(MAX_BACKOFF_MS, this.backoffMs ? this.backoffMs * 2 : 2000)
  }

  /**
   * The key expired (the phone was off for a long time). Its data is kept and scanning goes on offline; it asks for
   * a new key, which the server gives once an administrator pressed "Renew key" for this phone.
   */
  async renewExpiredKey(): Promise<boolean> {
    try {
      const r = await this.rt.api.request<{ token: string }>('POST', 'credential/rotate', {})
      await this.rt.setToken(r.token)
      return true
    } catch {
      return false // still waiting for "Renew key"; the error message tells the operator what to ask for
    }
  }

  // ---- steps ------------------------------------------------------------
  async refreshConfig(): Promise<void> {
    const t0 = Date.now()
    const bundle = await this.rt.api.request<ConfigBundle>('GET', 'config')
    const mid = (t0 + Date.now()) / 2
    await this.rt.applyBundle(bundle, mid)
  }

  async heartbeat(forceSyncDone = false): Promise<HeartbeatResponse> {
    const s = this.rt.getState()
    const t0 = Date.now()
    const res = await this.rt.api.request<HeartbeatResponse>('POST', 'heartbeat', {
      ...(await battery()),
      pending_queue_count: await this.rt.db.scanQueue.count(),
      config_version: s.config?.event?.config_version ?? null,
      ticket_delta_seq: await getMeta<number>(META.deltaSeq, 0, this.rt.db),
      local_ticket_count: await this.rt.db.tickets.count(),
      app_version: APP_VERSION,
      platform: typeof navigator !== 'undefined' ? navigator.userAgent.slice(0, 120) : null,
      force_sync_done: forceSyncDone,
    })
    const mid = (t0 + Date.now()) / 2
    if (res.server_time_ms) await this.rt.setClockOffset(res.server_time_ms - mid)
    await setMeta(META.lastHeartbeatAt, Date.now(), this.rt.db)
    this.rt.setSync({ clockWarning: false, reachable: true })
    await this.rt.setSuspended(false)
    const lease = parseServerTime(res.lease_expires_at)
    if (lease) await this.rt.setLease(lease)

    const cfg = this.rt.getState().config
    if (
      res.config_version !== (cfg?.event?.config_version ?? null) ||
      res.gate_id !== (cfg?.device.gate_id ?? null) ||
      res.event_id !== (cfg?.event?.id ?? null)
    ) {
      const oldEvent = cfg?.event?.id ?? null
      await this.refreshConfig()
      if (oldEvent && res.event_id !== oldEvent) {
        // Reassigned to another event: the ticket list must be replaced.
        this.forceSyncPending = true
      }
    }
    if (res.rotate_credential) {
      const r = await this.rt.api.request<{ token: string }>('POST', 'credential/rotate', {})
      await this.rt.setToken(r.token)
    }
    if (res.force_sync && !forceSyncDone) this.forceSyncPending = true
    return res
  }

  /**
   * The delta sequence and admissions cursor are counters of one server and one event. After switching to the
   * backup server (or back), or being moved to another event, they mean nothing: start over with a full
   * download. Stored before downloading, so a reload halfway through still finishes the download.
   */
  async checkCursorScope(): Promise<void> {
    const d = this.rt.db
    const eventId = this.rt.getState().config?.event?.id ?? ''
    const scope = `${this.rt.activeServerUrl()}|${eventId}`
    const stored = await getMeta<string | null>(META.cursorScope, null, d)
    if (stored === scope) return
    if (stored !== null) {
      const eventChanged = stored.slice(stored.lastIndexOf('|') + 1) !== eventId
      await setMeta(META.fullDownloadDone, false, d)
      await setMeta(META.deltaSeq, 0, d)
      await setMeta(META.admissionsCursor, null, d)
      if (eventChanged) await d.admissions.clear() // who is inside the old event says nothing about the new one
    }
    // null = a phone updated from an app version without this key: its cursors are for the current server/event
    await setMeta(META.cursorScope, scope, d)
  }

  /** Full keyset download (pages of 20k), written in chunks; old rows purged at the end. */
  async fullDownload(): Promise<void> {
    const d = this.rt.db
    const gen = (await getMeta<number>(META.ticketGen, 0, d)) + 1
    let after: string | null = null
    let firstMaxSeq: number | null = null
    let loaded = 0
    let pages = 0
    this.rt.setSync({ download: { loaded, pages, done: false } })
    do {
      const qs: string = `tickets?limit=${TICKET_PAGE_SIZE}` + (after ? `&after=${encodeURIComponent(after)}` : '')
      const page: TicketsPage = await this.rt.api.request<TicketsPage>('GET', qs)
      if (firstMaxSeq === null) firstMaxSeq = page.max_seq ?? 0
      const rows = normalizeRows(page.rows ?? [], page.columns)
      for (let i = 0; i < rows.length; i += PUT_CHUNK) {
        await putTickets(rows.slice(i, i + PUT_CHUNK).map((r) => rowToTicket(r, gen)), d)
        loaded += Math.min(PUT_CHUNK, rows.length - i)
        this.rt.setSync({ download: { loaded, pages, done: false } })
      }
      pages++
      after = page.next_cursor
    } while (after)
    await d.tickets.where('gen').below(gen).delete()
    await setMeta(META.ticketGen, gen, d)
    // Changes that happened during the download are re-pulled from the first page's seq.
    await setMeta(META.deltaSeq, firstMaxSeq ?? 0, d)
    await setMeta(META.fullDownloadDone, true, d)
    this.rt.setSync({ download: { loaded, pages, done: true }, ticketCount: await d.tickets.count() })
  }

  async pullDeltas(): Promise<number> {
    const d = this.rt.db
    const gen = await getMeta<number>(META.ticketGen, 1, d)
    let seq = await getMeta<number>(META.deltaSeq, 0, d)
    let total = 0
    for (let guard = 0; guard < 1000; guard++) {
      const page = await this.rt.api.request<ChangesPage>('GET', `ticket-changes?since=${seq}`)
      const rows = normalizeRows(page.rows ?? [], page.columns)
      if (rows.length) await putTickets(rows.map((r) => rowToTicket(r, gen)), d)
      total += rows.length
      seq = Math.max(seq, page.max_seq ?? seq)
      await setMeta(META.deltaSeq, seq, d)
      if (!page.has_more) break
    }
    return total
  }

  async pullAdmissions(): Promise<number> {
    const d = this.rt.db
    let cursor = await getMeta<string | null>(META.admissionsCursor, null, d)
    let total = 0
    for (let guard = 0; guard < 20; guard++) {
      const page = await this.rt.api.request<AdmissionsPage>('GET', 'admissions' + (cursor ? `?since=${encodeURIComponent(cursor)}` : ''))
      const rows = page.rows ?? []
      if (rows.length) {
        await d.transaction('rw', d.admissions, async () => {
          const existing = await d.admissions.bulkGet(rows.map((r) => r[0]))
          const merged = rows.map((r, i) =>
            mergeServerAdmission(existing[i], { ticketId: r[0], state: r[1], lastDeviceId: r[2], lastEventAt: parseServerTime(r[3]) ?? 0 }),
          )
          await d.admissions.bulkPut(merged)
        })
      }
      total += rows.length
      const next = page.cursor ?? cursor
      await setMeta(META.admissionsCursor, next, d)
      if (rows.length < 20000 || next === cursor) break
      cursor = next
    }
    return total
  }

  /** Uploads the durable queue in batches; only acked/rejected ids are removed. */
  async upload(): Promise<number> {
    const d = this.rt.db
    let sent = 0
    for (let guard = 0; guard < 10000; guard++) {
      const batch = await nextBatch(UPLOAD_BATCH, d)
      if (!batch.length) break
      const res = await this.rt.api.request<{ acked: string[]; rejected: Record<string, string> | unknown[] }>('POST', 'checkins', { events: batch })
      const rejected = res.rejected && !Array.isArray(res.rejected) ? res.rejected : {}
      const rejectedIds = Object.keys(rejected)
      if (rejectedIds.length) {
        const log = await getMeta<{ id: string; reason: string; at: number }[]>('rejectedLog', [], d)
        const add = rejectedIds.map((id) => ({ id, reason: String(rejected[id]), at: Date.now() }))
        await setMeta('rejectedLog', [...add, ...log].slice(0, 100), d)
      }
      await removeAcked(res.acked ?? [], rejectedIds, d)
      const removed = (res.acked?.length ?? 0) + rejectedIds.length
      sent += removed
      if (removed === 0) break
    }
    if (sent) {
      const t = Date.now()
      await setMeta(META.lastUploadAt, t, d)
      this.rt.setSync({ lastUploadAt: t })
    }
    return sent
  }

  get uploadRequested(): boolean {
    return this.uploadKick
  }
}
