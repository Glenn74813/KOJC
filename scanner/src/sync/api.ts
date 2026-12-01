/**
 * Device API client (docs/device-api.md §2): bearer token + ECDSA request signature
 * over METHOD\nPATH_WITH_QUERY\nTIMESTAMP\nsha256_hex(BODY), timestamp corrected by
 * the server clock offset.
 */
import { sha256Hex } from '../core/encoding'
import { signWithDeviceKey } from './deviceKey'

export const API_PREFIX = '/api/device/v1/'

export class ApiError extends Error {
  status: number
  code: string
  /** server Date header (ms) when visible, used to fix SIGNATURE_STALE */
  serverDateMs: number | null
  constructor(status: number, code: string, message: string, serverDateMs: number | null = null) {
    super(message)
    this.status = status
    this.code = code
    this.serverDateMs = serverDateMs
  }
}

/** Network failure / server unreachable (distinct from an HTTP error answer). */
export class NetworkError extends Error {}

export const WIPE_CODES = ['CREDENTIAL_INVALID', 'DEVICE_REVOKED', 'DEVICE_LOST']

export interface ApiClientOptions {
  baseUrl: () => string
  token: () => string | null
  privateKey: () => CryptoKey | null
  clockOffsetMs: () => number
  fetch?: typeof fetch
  timeoutMs?: number
}

export function joinUrl(base: string, path: string): URL {
  const b = base.endsWith('/') ? base : base + '/'
  return new URL(path.replace(/^\//, ''), b)
}

export function canonicalString(method: string, pathWithQuery: string, timestamp: string, bodyHashHex: string): string {
  return `${method.toUpperCase()}\n${pathWithQuery}\n${timestamp}\n${bodyHashHex}`
}

export class ApiClient {
  private opts: ApiClientOptions
  constructor(opts: ApiClientOptions) {
    this.opts = opts
  }

  private get fetchFn(): typeof fetch {
    return this.opts.fetch ?? ((...a: Parameters<typeof fetch>) => fetch(...a))
  }

  /** Unauthenticated JSON POST (enrollment only). */
  async postPublic<T>(path: string, body: unknown): Promise<{ status: number; data: T }> {
    const url = joinUrl(this.opts.baseUrl(), API_PREFIX + path)
    return this.send<T>(url, 'POST', JSON.stringify(body), { 'Content-Type': 'application/json' })
  }

  async request<T>(method: 'GET' | 'POST', path: string, body?: unknown): Promise<T> {
    const url = joinUrl(this.opts.baseUrl(), API_PREFIX + path)
    const token = this.opts.token()
    const key = this.opts.privateKey()
    if (!token) throw new ApiError(401, 'CREDENTIAL_INVALID', 'No device credential stored')
    const bodyText = method === 'GET' || body === undefined ? '' : JSON.stringify(body)
    const ts = String(Math.round(Date.now() + this.opts.clockOffsetMs()))
    const headers: Record<string, string> = {
      Authorization: `Bearer ${token}`,
      'X-Device-Timestamp': ts,
    }
    if (key) {
      const canonical = canonicalString(method, url.pathname + url.search, ts, await sha256Hex(bodyText))
      headers['X-Device-Signature'] = await signWithDeviceKey(key, canonical)
    }
    if (method !== 'GET') headers['Content-Type'] = 'application/json'
    const { data } = await this.send<T>(url, method, method === 'GET' ? undefined : bodyText, headers)
    return data
  }

  private async send<T>(url: URL, method: string, body: string | undefined, headers: Record<string, string>): Promise<{ status: number; data: T }> {
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null
    const timer = controller ? setTimeout(() => controller.abort(), this.opts.timeoutMs ?? 30000) : null
    let res: Response
    try {
      res = await this.fetchFn(url.toString(), { method, body, headers: { Accept: 'application/json', ...headers }, signal: controller?.signal, cache: 'no-store' })
    } catch (e) {
      throw new NetworkError(e instanceof Error ? e.message : 'Network error')
    } finally {
      if (timer) clearTimeout(timer)
    }
    let data: unknown = null
    const text = await res.text().catch(() => '')
    if (text) {
      try {
        data = JSON.parse(text)
      } catch {
        data = null
      }
    }
    if (!res.ok && res.status !== 201) {
      const d = (data ?? {}) as { code?: string; message?: string }
      const dateHdr = res.headers?.get?.('Date')
      const serverDate = dateHdr ? Date.parse(dateHdr) : NaN
      throw new ApiError(res.status, d.code ?? `HTTP_${res.status}`, d.message ?? `Server answered ${res.status}`, Number.isNaN(serverDate) ? null : serverDate)
    }
    if (data === null) throw new NetworkError('Server returned a non-JSON response (is the server URL correct?)')
    return { status: res.status, data: data as T }
  }
}
