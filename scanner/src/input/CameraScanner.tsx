import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { createDetector, type Detector } from './detector'

export type CameraProblem = 'insecure' | 'unsupported' | 'denied' | 'no-camera' | 'in-use' | 'other'

const PROBLEM_TEXT: Record<CameraProblem, { title: string; body: string }> = {
  insecure: {
    title: 'Camera blocked: page is not secure',
    body: 'Browsers only allow the camera on HTTPS (or http://localhost). Open the scanner through the on-site HTTPS address.',
  },
  unsupported: { title: 'This browser cannot use the camera', body: 'Use Chrome on Android or Safari on iOS.' },
  denied: {
    title: 'Camera permission denied',
    body: 'Allow the camera: tap the lock/“aA” icon in the address bar → Site settings → Camera → Allow, then reload.',
  },
  'no-camera': { title: 'No camera found', body: 'This device has no usable camera (or the chosen camera is gone). Pick another in Settings.' },
  'in-use': { title: 'Camera is busy', body: 'Another app is using the camera. Close it and tap Retry.' },
  other: { title: 'Camera error', body: 'The camera could not start. Tap Retry.' },
}

export function classifyCameraError(e: unknown): CameraProblem {
  const name = (e as { name?: string })?.name ?? ''
  if (name === 'NotAllowedError' || name === 'SecurityError') return 'denied'
  if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'no-camera'
  if (name === 'NotReadableError' || name === 'AbortError') return 'in-use'
  return 'other'
}

interface Props {
  cameraId: string | null
  paused: boolean
  onDetected: (rawValue: string, format: string) => void
}

/** Live camera view; decodes QR + Code 128 a few times per second. */
export function CameraScanner({ cameraId, paused, onDetected }: Props) {
  const videoRef = useRef<HTMLVideoElement>(null)
  const [problem, setProblem] = useState<CameraProblem | null>(null)
  const [engine, setEngine] = useState<string>('')
  const [attempt, setAttempt] = useState(0)
  const pausedRef = useRef(paused)
  const cbRef = useRef(onDetected)
  useLayoutEffect(() => {
    pausedRef.current = paused
    cbRef.current = onDetected
  })

  useEffect(() => {
    let stream: MediaStream | null = null
    let stopped = false
    let timer: ReturnType<typeof setTimeout> | null = null
    let detector: Detector | null = null

    async function start() {
      if (typeof window !== 'undefined' && !window.isSecureContext) return setProblem('insecure')
      if (!navigator.mediaDevices?.getUserMedia) return setProblem('unsupported')
      try {
        stream = await navigator.mediaDevices.getUserMedia({
          audio: false,
          video: cameraId
            ? { deviceId: { exact: cameraId }, width: { ideal: 1280 }, height: { ideal: 720 } }
            : { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
        })
      } catch (e) {
        return setProblem(classifyCameraError(e))
      }
      if (stopped) return stream.getTracks().forEach((t) => t.stop())
      const v = videoRef.current
      if (!v) return
      v.srcObject = stream
      await v.play().catch(() => undefined)
      try {
        detector = await createDetector()
        setEngine(detector.kind === 'native' ? 'native' : 'wasm')
      } catch {
        return setProblem('unsupported')
      }
      setProblem(null)
      loop()
    }

    async function loop() {
      if (stopped) return
      const v = videoRef.current
      if (!pausedRef.current && detector && v && v.readyState >= 2) {
        try {
          const found = await detector.detect(v)
          if (found.length && !pausedRef.current) cbRef.current(found[0].rawValue, found[0].format)
        } catch {
          /* transient decode errors are normal */
        }
      }
      timer = setTimeout(loop, 120)
    }

    void start()
    return () => {
      stopped = true
      if (timer) clearTimeout(timer)
      stream?.getTracks().forEach((t) => t.stop())
    }
  }, [cameraId, attempt])

  if (problem) {
    const p = PROBLEM_TEXT[problem]
    return (
      <div role="alert" className="flex flex-col gap-2 rounded-xl border border-amber-500 bg-amber-950/60 p-4 text-amber-100">
        <p className="text-lg font-bold">{p.title}</p>
        <p className="text-sm">{p.body}</p>
        <p className="text-sm font-semibold">You can still scan with a USB/Bluetooth barcode reader (HID) or type/look up the ticket below.</p>
        <button className="mt-1 min-h-12 rounded-lg bg-amber-600 px-4 font-bold text-white" onClick={() => setAttempt((a) => a + 1)}>
          Retry camera
        </button>
      </div>
    )
  }
  return (
    <div className="relative overflow-hidden rounded-xl bg-black">
      <video ref={videoRef} className="aspect-[4/3] w-full object-cover" playsInline muted />
      <div className="pointer-events-none absolute inset-8 rounded-lg border-4 border-white/60" />
      {engine && <span className="absolute right-2 bottom-2 rounded bg-black/60 px-2 text-xs text-slate-300">{engine}</span>}
    </div>
  )
}
