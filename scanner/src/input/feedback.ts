/** Beeps (WebAudio, no files) and vibration patterns per result. */
import { isAdmitting, isDenied, ResultCode } from '../core/resultCodes'

let ctx: AudioContext | null = null
function audio(): AudioContext | null {
  try {
    const C = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
    if (!C) return null
    ctx ??= new C()
    if (ctx.state === 'suspended') void ctx.resume()
    return ctx
  } catch {
    return null
  }
}

function tone(freq: number, startS: number, durS: number, type: OscillatorType = 'sine'): void {
  const a = audio()
  if (!a) return
  const osc = a.createOscillator()
  const gain = a.createGain()
  osc.type = type
  osc.frequency.value = freq
  const t = a.currentTime + startS
  gain.gain.setValueAtTime(0.0001, t)
  gain.gain.exponentialRampToValueAtTime(0.4, t + 0.01)
  gain.gain.exponentialRampToValueAtTime(0.0001, t + durS)
  osc.connect(gain).connect(a.destination)
  osc.start(t)
  osc.stop(t + durS + 0.02)
}

/** Call from a user gesture once so iOS allows audio later. */
export function unlockAudio(): void {
  audio()
}

export function playFeedback(code: ResultCode, opts: { sound: boolean; vibration: boolean }): void {
  if (opts.sound) {
    if (isAdmitting(code)) tone(1320, 0, 0.15)
    else if (code === ResultCode.EXIT_OK) {
      tone(880, 0, 0.1)
      tone(660, 0.12, 0.1)
    } else if (code === ResultCode.WRONG_GATE) {
      tone(660, 0, 0.15, 'square')
      tone(660, 0.22, 0.15, 'square')
    } else if (code === ResultCode.DUPLICATE) {
      tone(440, 0, 0.12, 'square')
      tone(440, 0.16, 0.12, 'square')
      tone(440, 0.32, 0.12, 'square')
    } else if (isDenied(code)) tone(180, 0, 0.6, 'sawtooth')
  }
  if (opts.vibration && typeof navigator !== 'undefined' && 'vibrate' in navigator) {
    const pattern = isAdmitting(code) ? [80] : code === ResultCode.EXIT_OK ? [40, 60, 40] : code === ResultCode.WRONG_GATE ? [200, 100, 200] : [400, 100, 400]
    try {
      navigator.vibrate(pattern)
    } catch {
      /* ignore */
    }
  }
}
