import { useState, type FormEvent } from 'react'
import { enroll } from '../sync/enroll'
import { useRuntime, useRuntimeState } from './useRuntime'

const WIPE_TEXT: Record<string, string> = {
  CREDENTIAL_INVALID: 'This phone’s credential was revoked or expired. Local event data was erased.',
  DEVICE_REVOKED: 'This phone was revoked by an administrator. Local event data was erased.',
  DEVICE_LOST: 'This phone was reported lost. Local event data was erased.',
}

export function EnrollScreen() {
  const rt = useRuntime()
  const s = useRuntimeState()
  const [server, setServer] = useState(s.serverUrl)
  const [code, setCode] = useState('')
  const [name, setName] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function submit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setError(null)
    try {
      await enroll(rt, { serverUrl: server, code, name })
    } catch (err) {
      setError(err instanceof Error ? err.message : String(err))
    } finally {
      setBusy(false)
    }
  }

  async function exportScans() {
    const rows = await rt.db.scanQueue.orderBy('createdAt').toArray()
    const blob = new Blob([JSON.stringify({ exported_at: new Date().toISOString(), device_uuid: s.deviceUuid, events: rows.map((r) => r.payload) }, null, 2)], {
      type: 'application/json',
    })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = `kojc-unsynced-scans-${new Date().toISOString().replace(/[:.]/g, '-')}.json`
    a.click()
    setTimeout(() => URL.revokeObjectURL(a.href), 5000)
  }

  return (
    <main className="mx-auto flex w-full max-w-md flex-1 flex-col gap-4 p-4">
      <div className="text-center">
        <p className="text-2xl font-bold">This device is not enrolled</p>
        <p className="mt-1 text-slate-400">Ask a Gate Supervisor for a pairing code. Scanning is disabled until this phone is enrolled.</p>
      </div>

      {s.wipedReason && (
        <div role="alert" className="rounded-lg border border-red-500 bg-red-950/60 p-3 text-red-100">
          {WIPE_TEXT[s.wipedReason] ?? `This phone was signed out (${s.wipedReason}).`}
        </div>
      )}

      {s.sync.pending > 0 && (
        <div role="alert" className="flex flex-col gap-2 rounded-lg border border-amber-500 bg-amber-950/60 p-3 text-amber-100">
          <p className="font-semibold">
            {s.sync.pending} scan{s.sync.pending === 1 ? ' from a previous enrollment was' : 's from a previous enrollment were'} not uploaded.
          </p>
          <p className="text-sm">They are kept on this phone and will be uploaded after re-enrollment. A supervisor can also export them.</p>
          <button type="button" onClick={exportScans} className="min-h-12 rounded-lg bg-amber-600 font-bold text-white">
            Export scans (JSON)
          </button>
        </div>
      )}

      <form onSubmit={submit} className="flex flex-col gap-3">
        <label className="flex flex-col gap-1">
          <span className="text-sm text-slate-300">Server address</span>
          <input
            className="min-h-12 rounded-lg bg-slate-800 px-3 text-lg"
            value={server}
            onChange={(e) => setServer(e.target.value)}
            inputMode="url"
            autoCapitalize="off"
            autoCorrect="off"
            placeholder="https://onsite.kojc.local"
          />
        </label>
        <label className="flex flex-col gap-1">
          <span className="text-sm text-slate-300">Pairing code</span>
          <input
            className="min-h-14 rounded-lg bg-slate-800 px-3 text-center font-mono text-2xl tracking-widest uppercase"
            value={code}
            onChange={(e) => setCode(e.target.value)}
            placeholder="XXXX-XXXX-XXXX"
            autoCapitalize="characters"
            autoCorrect="off"
            autoComplete="off"
            maxLength={20}
            required
          />
        </label>
        <label className="flex flex-col gap-1">
          <span className="text-sm text-slate-300">Phone name (optional)</span>
          <input className="min-h-12 rounded-lg bg-slate-800 px-3" value={name} onChange={(e) => setName(e.target.value)} placeholder="Gate 1 phone A" />
        </label>
        {error && (
          <p role="alert" className="rounded-lg bg-red-900/70 p-3 text-red-100">
            {error}
          </p>
        )}
        <button disabled={busy} className="min-h-14 rounded-xl bg-emerald-600 text-xl font-bold text-white disabled:opacity-60">
          {busy ? 'Enrolling…' : 'Enroll this phone'}
        </button>
      </form>
      <p className="text-center text-xs text-slate-500">Device ID: {s.deviceUuid ?? '…'}</p>
    </main>
  )
}
