/** Result codes. Must match app/app/Support/ResultCode.php exactly. */
export const ResultCode = {
  VALID: 'VALID',
  REENTRY_OK: 'REENTRY_OK',
  EXIT_OK: 'EXIT_OK',
  OVERRIDE_ADMITTED: 'OVERRIDE_ADMITTED',
  WRONG_GATE: 'WRONG_GATE',
  DUPLICATE: 'DUPLICATE',
  DENIED_SIGNATURE: 'DENIED_SIGNATURE',
  DENIED_WRONG_EVENT: 'DENIED_WRONG_EVENT',
  DENIED_STATUS: 'DENIED_STATUS',
  DENIED_EXPIRED: 'DENIED_EXPIRED',
  DENIED_UNKNOWN: 'DENIED_UNKNOWN',
  DENIED_GATE_INACTIVE: 'DENIED_GATE_INACTIVE',
  DENIED_LEASE_EXPIRED: 'DENIED_LEASE_EXPIRED',
  DENIED_NO_GATE: 'DENIED_NO_GATE',
} as const

export type ResultCode = (typeof ResultCode)[keyof typeof ResultCode]

export const ALL_RESULT_CODES: readonly ResultCode[] = Object.values(ResultCode)

/** Results that let the attendee in. */
export const ADMITTING: readonly ResultCode[] = [ResultCode.VALID, ResultCode.REENTRY_OK, ResultCode.OVERRIDE_ADMITTED]

export function isAdmitting(code: ResultCode): boolean {
  return ADMITTING.includes(code)
}

export function isDenied(code: ResultCode): boolean {
  return code.startsWith('DENIED_')
}

/** Short operator-facing labels. */
export const RESULT_LABELS: Record<ResultCode, string> = {
  VALID: 'VALID — ADMIT',
  REENTRY_OK: 'RE-ENTRY — ADMIT',
  EXIT_OK: 'EXIT RECORDED',
  OVERRIDE_ADMITTED: 'OVERRIDE — ADMIT',
  WRONG_GATE: 'VALID TICKET — WRONG GATE',
  DUPLICATE: 'ALREADY ADMITTED',
  DENIED_SIGNATURE: 'DENIED — INVALID / FORGED CODE',
  DENIED_WRONG_EVENT: 'DENIED — WRONG EVENT',
  DENIED_STATUS: 'DENIED — TICKET NOT ACTIVE',
  DENIED_EXPIRED: 'DENIED — TICKET EXPIRED',
  DENIED_UNKNOWN: 'DENIED — UNKNOWN CODE',
  DENIED_GATE_INACTIVE: 'DENIED — GATE INACTIVE',
  DENIED_LEASE_EXPIRED: 'SCANNING LOCKED — RECONNECT',
  DENIED_NO_GATE: 'DENIED — NO GATE ASSIGNED',
}

/**
 * manual_code = ticket code typed on the scan screen; manual_lookup = person picked by name/phone in Lookup;
 * group_list = admitted from the group list shown after scanning a group's ticket
 */
export type InputMethod = 'camera_qr' | 'camera_code128' | 'hid' | 'manual_code' | 'manual_lookup' | 'group_list'
