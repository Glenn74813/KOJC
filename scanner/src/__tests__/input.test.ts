import { describe, expect, it, vi } from 'vitest'
import { ResultCode, type InputMethod } from '../core/resultCodes'
import { validate } from '../core/validate'
import { createHidListener } from '../input/hid'
import { createInputRouter } from '../input/router'
import { makeConfig, memoryCtx, signQr, ticket, tid } from './helpers/fixtures'

function keyEvent(key: string, target: EventTarget | null = null) {
  return { key, target, preventDefault: vi.fn(), ctrlKey: false, altKey: false, metaKey: false }
}

/** Types `text` with `gapMs` between keys, then the terminator. */
function type(l: ReturnType<typeof createHidListener>, clock: { t: number }, text: string, gapMs: number, terminator = 'Enter', target: EventTarget | null = null) {
  const evs = []
  for (const ch of text) {
    clock.t += gapMs
    const e = keyEvent(ch, target)
    l.handle(e)
    evs.push(e)
  }
  clock.t += gapMs
  const end = keyEvent(terminator, target)
  l.handle(end)
  return end
}

describe('HID keyboard-wedge listener', () => {
  it('turns a fast burst + Enter into one scan and swallows the Enter', () => {
    const onScan = vi.fn()
    const clock = { t: 0 }
    const l = createHidListener({ onScan, now: () => clock.t, target: new EventTarget() })
    const end = type(l, clock, 'ABCD234567', 8)
    expect(onScan).toHaveBeenCalledTimes(1)
    expect(onScan).toHaveBeenCalledWith('ABCD234567')
    expect(end.preventDefault).toHaveBeenCalled()
    l.stop()
  })

  it('ignores slow human typing (e.g. in a search field)', () => {
    const onScan = vi.fn()
    const clock = { t: 0 }
    const l = createHidListener({ onScan, now: () => clock.t, target: new EventTarget() })
    const end = type(l, clock, 'juan dela cruz', 180)
    expect(onScan).not.toHaveBeenCalled()
    expect(end.preventDefault).not.toHaveBeenCalled()
  })

  it('supports a Tab terminator and ignores elements marked data-hid-ignore', () => {
    const onScan = vi.fn()
    const clock = { t: 0 }
    const l = createHidListener({ onScan, terminator: 'Tab', now: () => clock.t, target: new EventTarget() })
    type(l, clock, 'ABCD234567', 5, 'Tab')
    expect(onScan).toHaveBeenCalledWith('ABCD234567')
    const field = document.createElement('input')
    field.setAttribute('data-hid-ignore', '')
    document.body.appendChild(field)
    type(l, clock, 'ZZZZ999999', 5, 'Tab', field)
    expect(onScan).toHaveBeenCalledTimes(1)
  })

  it('listens to real keydown events on the target', () => {
    const onScan = vi.fn()
    const target = new EventTarget()
    let t = 0
    const l = createHidListener({ onScan, now: () => (t += 5), target })
    for (const ch of 'K1.ABCDEFG') target.dispatchEvent(Object.assign(new Event('keydown'), { key: ch }))
    target.dispatchEvent(Object.assign(new Event('keydown'), { key: 'Enter' }))
    expect(onScan).toHaveBeenCalledWith('K1.ABCDEFG')
    l.stop()
  })
})

describe('HID and camera reach the same validate() pipeline', () => {
  it('both routes call the single submit function, which runs validate()', async () => {
    const T1 = tid(1)
    const ctx = memoryCtx(makeConfig(), [ticket(T1, { shortCode: 'ABCD234567' })])
    const results: { method: InputMethod; code: ResultCode }[] = []
    const pending: Promise<void>[] = []
    const submit = vi.fn((raw: string, method: InputMethod) => {
      // stored by scan order: the checks run in parallel and may finish in any order (the QR one verifies a signature)
      const i = pending.length
      pending.push(validate(raw, method, ctx).then((r) => void (results[i] = { method, code: r.decision.resultCode })))
    })
    const router = createInputRouter(submit)
    const clock = { t: 0 }
    const hid = createHidListener({ onScan: router.fromHid, now: () => clock.t, target: new EventTarget() })

    type(hid, clock, 'ABCD234567', 5)
    router.fromCamera('ABCD234567', 'code_128')
    router.fromCamera(signQr({ ticketId: T1 }), 'qr_code')
    await Promise.all(pending)

    expect(submit).toHaveBeenCalledTimes(3)
    expect(results).toEqual([
      { method: 'hid', code: 'VALID' },
      { method: 'camera_code128', code: 'VALID' },
      { method: 'camera_qr', code: 'VALID' },
    ])
  })

  it('suppresses the same camera value seen repeatedly within the repeat window', () => {
    let now = 0
    const submit = vi.fn()
    const router = createInputRouter(submit, { repeatMs: 3000, now: () => now })
    router.fromCamera('ABCD234567', 'code_128')
    now = 500
    router.fromCamera('ABCD234567', 'code_128')
    now = 3600
    router.fromCamera('ABCD234567', 'code_128')
    expect(submit).toHaveBeenCalledTimes(2)
  })
})
