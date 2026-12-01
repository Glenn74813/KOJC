import { useState, type FormEvent } from 'react'
import { CameraScanner } from '../input/CameraScanner'
import type { InputRouter } from '../input/router'
import { GateBanner } from './GateBanner'
import { SyncStrip } from './SyncStrip'
import { useRuntimeState } from './useRuntime'

interface Props {
  router: InputRouter
  paused: boolean
  leaseExpired: boolean
}

export function ScanScreen({ router, paused, leaseExpired }: Props) {
  const s = useRuntimeState()
  const [code, setCode] = useState('')
  const [cameraOn, setCameraOn] = useState(true)

  function submitCode(e: FormEvent) {
    e.preventDefault()
    if (!code.trim()) return
    router.fromManualCode(code)
    setCode('')
  }

  return (
    <div className="flex flex-col gap-3 p-3">
      <GateBanner />
      <SyncStrip />
      {s.suspended && (
        <div role="alert" className="rounded-xl bg-red-800 p-4 text-center text-xl font-bold">
          Device suspended — contact supervisor
        </div>
      )}
      {leaseExpired && !s.suspended && (
        <div role="alert" className="rounded-xl bg-red-800 p-4 text-center">
          <p className="text-xl font-bold">Scanning locked — lease expired</p>
          <p className="text-sm">Connect this phone to the staff Wi-Fi so it can reach the server.</p>
        </div>
      )}
      {!s.suspended && !s.config?.event && (
        <div role="status" className="rounded-xl bg-slate-800 p-5 text-center">
          <p className="text-xl font-bold">Enrolled — waiting for an event</p>
          <p className="mt-2 text-sm text-slate-300">
            This phone is set up. An admin assigns it to an event in Configuration → Devices; it then downloads the tickets and is ready to scan.
            Keep it on the staff Wi-Fi.
          </p>
        </div>
      )}
      {!s.suspended && s.config?.event && (
        <>
          {cameraOn ? (
            <CameraScanner cameraId={s.settings.cameraId} paused={paused} onDetected={router.fromCamera} />
          ) : (
            <p className="rounded-xl bg-slate-800 p-6 text-center text-slate-400">Camera off — HID reader and manual entry still work.</p>
          )}
          <button className="min-h-12 rounded-lg bg-slate-700 text-sm" onClick={() => setCameraOn((v) => !v)}>
            {cameraOn ? 'Turn camera off (use HID reader)' : 'Turn camera on'}
          </button>
          <form onSubmit={submitCode} className="flex gap-2" data-hid-ignore>
            <input
              value={code}
              onChange={(e) => setCode(e.target.value)}
              placeholder="Type ticket code"
              autoCapitalize="characters"
              autoComplete="off"
              className="min-h-14 flex-1 rounded-lg bg-slate-800 px-3 font-mono text-xl uppercase"
            />
            <button className="min-h-14 rounded-lg bg-[#0800b5] px-5 text-lg font-bold">Check</button>
          </form>
        </>
      )}
    </div>
  )
}
