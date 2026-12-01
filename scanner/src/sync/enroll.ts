/** Enrollment (docs/device-api.md §1). */
import { normalizePairingCode } from '../core/qr'
import type { ConfigBundle } from '../core/types'
import { META, setMeta } from '../db'
import type { ScannerRuntime } from '../state/runtime'
import { APP_VERSION } from '../state/version'
import { ApiError } from './api'
import { createDeviceKey } from './deviceKey'

interface EnrollResponse {
  device_id: string
  token: string
  config: ConfigBundle
  /** Not in the current contract; accepted if the server adds it (pins the bundle key, TOFU). */
  bundle_public_key?: string
}

export function normalizeServerUrl(input: string): string {
  let s = input.trim().replace(/\/+$/, '')
  if (s && !/^https?:\/\//i.test(s)) s = 'http://' + s
  return s
}

export async function enroll(rt: ScannerRuntime, p: { serverUrl: string; code: string; name?: string }): Promise<void> {
  const code = normalizePairingCode(p.code)
  if (code.length !== 12) throw new Error('A pairing code has 12 characters (XXXX-XXXX-XXXX).')
  const serverUrl = normalizeServerUrl(p.serverUrl)
  if (!serverUrl) throw new Error('Enter the server address.')
  await rt.updateServers({ serverUrl, useBackup: false })
  await setMeta(META.serverUrl, serverUrl, rt.db)

  const key = await createDeviceKey(rt.db)
  const ua = typeof navigator !== 'undefined' ? navigator.userAgent : ''
  let res: { status: number; data: EnrollResponse }
  try {
    res = await rt.api.postPublic<EnrollResponse>('enroll', {
      code,
      device_uuid: rt.getState().deviceUuid,
      name: p.name?.trim() || null,
      platform: platformLabel(ua),
      user_agent: ua.slice(0, 500),
      app_version: APP_VERSION,
      public_key: key.publicKeySpki,
    })
  } catch (e) {
    await rt.db.deviceKey.clear()
    if (e instanceof ApiError && e.code === 'ENROLLMENT_FAILED') throw new Error('Pairing code is wrong, used or expired. Ask the supervisor for a new code.')
    if (e instanceof ApiError && e.status === 429) throw new Error('Too many attempts. Wait a minute and try again.')
    throw e
  }
  const d = res.data
  await rt.completeEnrollment({
    deviceId: d.device_id,
    token: d.token,
    bundle: d.config,
    bundlePublicKey: d.bundle_public_key ?? null,
    serverUrl,
    privateKey: key.privateKey,
  })
}

export function platformLabel(ua: string): string {
  const android = /Android (\d+(\.\d+)?)/.exec(ua)
  const ios = /OS (\d+)_(\d+)/.exec(ua)
  const browser = /SamsungBrowser/.test(ua) ? 'Samsung Internet' : /CriOS|Chrome/.test(ua) ? 'Chrome' : /Firefox|FxiOS/.test(ua) ? 'Firefox' : /Safari/.test(ua) ? 'Safari' : 'Browser'
  const os = android ? `Android ${android[1]}` : ios && /iPhone|iPad/.test(ua) ? `iOS ${ios[1]}.${ios[2]}` : /Windows/.test(ua) ? 'Windows' : /Mac OS X/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : 'Unknown'
  return `${os} / ${browser}`
}
