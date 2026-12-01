/** Offline supervisor PIN check: hex(PBKDF2-HMAC-SHA256(pin, utf8(salt), iterations, 32 bytes)) === pin_hash. */
import { bytesToHex, utf8 } from './encoding'
import type { ConfigSupervisor } from './types'

export async function pbkdf2Hex(pin: string, salt: string, iterations: number): Promise<string> {
  const key = await crypto.subtle.importKey('raw', utf8(pin) as BufferSource, 'PBKDF2', false, ['deriveBits'])
  const bits = await crypto.subtle.deriveBits(
    { name: 'PBKDF2', hash: 'SHA-256', salt: utf8(salt) as BufferSource, iterations },
    key,
    256,
  )
  return bytesToHex(new Uint8Array(bits))
}

function constantTimeEqual(a: string, b: string): boolean {
  if (a.length !== b.length) return false
  let r = 0
  for (let i = 0; i < a.length; i++) r |= a.charCodeAt(i) ^ b.charCodeAt(i)
  return r === 0
}

export async function verifySupervisorPin(sup: ConfigSupervisor, pin: string): Promise<boolean> {
  if (!pin) return false
  const h = await pbkdf2Hex(pin, sup.pin_salt, sup.iterations)
  return constantTimeEqual(h, sup.pin_hash.toLowerCase())
}
