/** Ed25519 verification for QR credentials and config bundles. */
import * as ed from '@noble/ed25519'
import { sha512 } from '@noble/hashes/sha2.js'
import { base64ToBytes, utf8 } from './encoding'
import type { DecodedQr } from './qr'
import type { ConfigKey } from './types'

ed.hashes.sha512 = sha512
ed.hashes.sha512Async = (m: Uint8Array) => Promise.resolve(sha512(m))

const keyCache = new Map<string, Uint8Array | null>()

function publicKeyBytes(b64: string): Uint8Array | null {
  let k = keyCache.get(b64)
  if (k === undefined) {
    const bytes = base64ToBytes(b64)
    k = bytes && bytes.length === 32 ? bytes : null
    keyCache.set(b64, k)
  }
  return k
}

export function verifyEd25519(publicKeyB64: string, message: Uint8Array, signature: Uint8Array): boolean {
  const pub = publicKeyBytes(publicKeyB64)
  if (!pub || signature.length !== 64) return false
  try {
    return ed.verify(signature, message, pub)
  } catch {
    return false
  }
}

export type QrVerifyResult = { ok: true; key: ConfigKey } | { ok: false; reason: 'unknown_kid' | 'bad_signature' }

/** Verifies a decoded QR against the config's ticket/walk-in keys. Retired keys still verify old tickets. */
export function verifyQr(qr: DecodedQr, keys: readonly ConfigKey[]): QrVerifyResult {
  const key = keys.find((k) => k.kid === qr.kid && (k.status === 'active' || k.status === 'retired'))
  if (!key || (key.purpose !== 'ticket' && key.purpose !== 'walkin')) return { ok: false, reason: 'unknown_kid' }
  return verifyEd25519(key.public_key, qr.message, qr.signature) ? { ok: true, key } : { ok: false, reason: 'bad_signature' }
}

/** Verifies a ConfigBundle signature over the exact payload string. */
export function verifyBundleSignature(payload: string, signatureB64: string, bundlePublicKeyB64: string): boolean {
  const sig = base64ToBytes(signatureB64)
  return !!sig && verifyEd25519(bundlePublicKeyB64, utf8(payload), sig)
}
