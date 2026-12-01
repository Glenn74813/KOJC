/**
 * Every input source converges on ONE submit function (the runtime's scan
 * pipeline → validate()). This module only maps sources to input_method.
 */
import type { InputMethod } from '../core/resultCodes'

export type SubmitFn = (raw: string, method: InputMethod) => unknown

export interface InputRouter {
  fromCamera(rawValue: string, format: string): void
  fromHid(text: string): void
  fromManualCode(text: string): void
}

/** Same camera value is ignored for `repeatMs` (the camera sees a held-up code many times per second). */
export function createInputRouter(submit: SubmitFn, opts: { repeatMs?: number; now?: () => number } = {}): InputRouter {
  const repeatMs = opts.repeatMs ?? 3000
  const now = opts.now ?? (() => Date.now())
  let lastValue = ''
  let lastAt = -Infinity
  return {
    fromCamera(rawValue, format) {
      const t = now()
      if (rawValue === lastValue && t - lastAt < repeatMs) return
      lastValue = rawValue
      lastAt = t
      const method: InputMethod = format === 'qr_code' || rawValue.startsWith('K1.') ? 'camera_qr' : 'camera_code128'
      submit(rawValue, method)
    },
    fromHid(text) {
      submit(text, 'hid')
    },
    /** Code typed by the operator on the scan screen (no camera/reader involved). */
    fromManualCode(text) {
      submit(text, 'manual_lookup')
    },
  }
}
