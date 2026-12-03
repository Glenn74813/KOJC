import type { ConfigBundle, ConfigPayload, TicketWireRow } from '../../core/types'

export interface MockServerState {
  config: ConfigPayload
  tickets: TicketWireRow[]
  changes: { seq: number; row: TicketWireRow }[]
  admissions: [string, 'inside' | 'outside', string | null, string | null][]
  received: unknown[]
  rejectIds: Set<string>
  down: boolean
  authError: { status: number; code: string } | null
  heartbeat: { force_sync: boolean; rotate_credential: boolean; config_version_override?: number }
  requests: { method: string; path: string; headers: Record<string, string>; body: string | undefined }[]
  token: string
  /** the key has expired: only credential/rotate may work, and only when renewAllowed ("Renew key" pressed) */
  keyExpired: boolean
  renewAllowed: boolean
}

export function bundleOf(config: ConfigPayload): ConfigBundle {
  return { payload: JSON.stringify(config), kid: 3, signature: '' }
}

/** A tiny fake of the Laravel device API, enough for sync tests. */
export function createMockServer(config: ConfigPayload, tickets: TicketWireRow[] = []) {
  const st: MockServerState = {
    config,
    tickets,
    changes: [],
    admissions: [],
    received: [],
    rejectIds: new Set(),
    down: false,
    authError: null,
    heartbeat: { force_sync: false, rotate_credential: false },
    requests: [],
    token: 'dev1.secret',
    keyExpired: false,
    renewAllowed: false,
  }
  const json = (status: number, data: unknown) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } })

  const fetchFn = (async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input))
    const method = init?.method ?? 'GET'
    const headers = (init?.headers ?? {}) as Record<string, string>
    st.requests.push({ method, path: url.pathname + url.search, headers, body: init?.body as string | undefined })
    if (st.down) throw new TypeError('Failed to fetch')
    const path = url.pathname.replace('/api/device/v1/', '')
    if (path === 'enroll') {
      return json(201, { device_id: st.config.device.id, token: st.token, config: bundleOf(st.config) })
    }
    if (st.authError) return json(st.authError.status, { code: st.authError.code, message: 'nope' })
    if (headers.Authorization !== `Bearer ${st.token}`) return json(401, { code: 'CREDENTIAL_INVALID', message: 'bad token' })
    if (st.keyExpired) {
      if (path !== 'credential/rotate' || !st.renewAllowed) return json(401, { code: 'CREDENTIAL_EXPIRED', message: 'key expired' })
      st.keyExpired = false
      st.renewAllowed = false
    }
    const q = url.searchParams
    switch (path) {
      case 'config':
        return json(200, bundleOf(st.config))
      case 'tickets': {
        const limit = Number(q.get('limit'))
        const after = q.get('after')
        const sorted = [...st.tickets].sort((a, b) => (a[0] < b[0] ? -1 : 1))
        const rows = sorted.filter((r) => !after || r[0] > after).slice(0, limit)
        return json(200, { rows, next_cursor: rows.length === limit ? rows[rows.length - 1][0] : null, max_seq: st.changes.at(-1)?.seq ?? 0, columns: [] })
      }
      case 'ticket-changes': {
        const since = Number(q.get('since') ?? 0)
        const ch = st.changes.filter((c) => c.seq > since)
        return json(200, { rows: ch.map((c) => c.row), max_seq: ch.at(-1)?.seq ?? since, has_more: false })
      }
      case 'admissions':
        return json(200, { rows: st.admissions, cursor: st.admissions.length ? '2026-12-05 08:00:00.000' : (q.get('since') ?? null) })
      case 'checkins': {
        const body = JSON.parse(String(init?.body)) as { events: { id: string }[] }
        st.received.push(...body.events)
        const acked = body.events.filter((e) => !st.rejectIds.has(e.id)).map((e) => e.id)
        const rejected = Object.fromEntries(body.events.filter((e) => st.rejectIds.has(e.id)).map((e) => [e.id, 'invalid']))
        return json(200, { acked, rejected })
      }
      case 'heartbeat':
        return json(200, {
          server_time_ms: Date.now(),
          config_version: st.heartbeat.config_version_override ?? st.config.event?.config_version ?? null,
          gate_id: st.config.device.gate_id,
          event_id: st.config.event?.id ?? null,
          force_sync: st.heartbeat.force_sync,
          rotate_credential: st.heartbeat.rotate_credential,
          lease_expires_at: new Date(Date.now() + 12 * 3600_000).toISOString(),
        })
      case 'credential/rotate':
        st.token = 'dev1.rotated'
        st.heartbeat.rotate_credential = false
        return json(200, { token: st.token })
    }
    return json(404, { code: 'NOT_FOUND' })
  }) as typeof fetch

  return { state: st, fetch: fetchFn }
}
