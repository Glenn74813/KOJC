/**
 * HID keyboard-wedge listener. Barcode readers "type" the code very fast and
 * finish with a terminator (Enter by default). Human typing is slower, so a
 * burst counts as a scan only if every gap between keys is ≤ maxInterKeyMs.
 */
import type { HidTerminator } from '../state/settings'

export interface HidOptions {
  onScan: (text: string) => void
  terminator?: HidTerminator
  maxInterKeyMs?: number
  minLength?: number
  /** idle time that ends a scan when terminator is 'none' */
  idleMs?: number
  target?: Pick<EventTarget, 'addEventListener' | 'removeEventListener'>
  now?: () => number
}

/** Elements marked data-hid-ignore (e.g. the HID test field) receive keys normally. */
function ignored(t: EventTarget | null): boolean {
  const el = t as (Element & { closest?: (s: string) => Element | null }) | null
  return !!el?.closest?.('[data-hid-ignore]')
}

export interface HidListener {
  stop(): void
  /** exposed for tests: feed a keydown */
  handle(e: Pick<KeyboardEvent, 'key' | 'target' | 'preventDefault' | 'ctrlKey' | 'altKey' | 'metaKey'>): void
}

export function createHidListener(opts: HidOptions): HidListener {
  const terminator = opts.terminator ?? 'Enter'
  const maxGap = opts.maxInterKeyMs ?? 50
  const minLength = opts.minLength ?? 4
  const idleMs = opts.idleMs ?? 100
  const now = opts.now ?? (() => performance.now())
  let buf = ''
  let last = 0
  let fast = true
  let idleTimer: ReturnType<typeof setTimeout> | null = null

  const reset = () => {
    buf = ''
    fast = true
  }
  const emit = (): boolean => {
    const text = buf
    const ok = fast && text.length >= minLength
    reset()
    if (ok) opts.onScan(text)
    return ok
  }

  const handle: HidListener['handle'] = (e) => {
    if (ignored(e.target)) return
    if (e.ctrlKey || e.altKey || e.metaKey) return
    const t = now()
    if (terminator !== 'none' && e.key === terminator) {
      if (buf && t - last <= maxGap * 4 && emit()) e.preventDefault()
      else reset()
      return
    }
    if (e.key.length !== 1) return // Shift etc.
    if (buf && t - last > maxGap) {
      // slow gap: this is human typing → start over from this key
      buf = ''
      fast = true
    }
    buf += e.key
    last = t
    if (terminator === 'none') {
      if (idleTimer) clearTimeout(idleTimer)
      idleTimer = setTimeout(emit, idleMs)
    }
  }

  const listener = (e: Event) => handle(e as KeyboardEvent)
  const target = opts.target ?? (typeof window !== 'undefined' ? window : undefined)
  target?.addEventListener('keydown', listener, true)
  return {
    stop() {
      target?.removeEventListener('keydown', listener, true)
      if (idleTimer) clearTimeout(idleTimer)
    },
    handle,
  }
}
