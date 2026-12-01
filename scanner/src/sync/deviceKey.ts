/** ECDSA P-256 device key: generated non-extractable, the CryptoKey object lives in IndexedDB. */
import { bytesToBase64 } from '../core/encoding'
import { db, type DeviceKeyRow, type ScannerDB } from '../db'

export async function createDeviceKey(database: ScannerDB = db): Promise<DeviceKeyRow> {
  const pair = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify'])
  // Public keys are always exportable, even when the pair is generated with extractable=false.
  const spki = new Uint8Array(await crypto.subtle.exportKey('spki', pair.publicKey))
  const row: DeviceKeyRow = { id: 'device', privateKey: pair.privateKey, publicKey: pair.publicKey, publicKeySpki: bytesToBase64(spki) }
  await database.deviceKey.put(row)
  return row
}

export async function getDeviceKey(database: ScannerDB = db): Promise<DeviceKeyRow | undefined> {
  return database.deviceKey.get('device')
}

/** Raw r||s (IEEE P1363, 64 bytes) — what WebCrypto returns and what the server expects. */
export async function signWithDeviceKey(key: CryptoKey, data: string): Promise<string> {
  const sig = await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, key, new TextEncoder().encode(data))
  return bytesToBase64(new Uint8Array(sig))
}
