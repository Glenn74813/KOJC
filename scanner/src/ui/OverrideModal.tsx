import { useState, type FormEvent } from 'react'
import type { CheckinEvent } from '../core/types'
import { useRuntime, useRuntimeState } from './useRuntime'

interface Props {
  previous: CheckinEvent
  onDone: (ev: CheckinEvent | null) => void
}

/** Supervisor PIN (verified offline with PBKDF2) + mandatory reason → OVERRIDE_ADMITTED. */
export function OverrideModal({ previous, onDone }: Props) {
  const rt = useRuntime()
  const s = useRuntimeState()
  const sups = s.config?.supervisors ?? []
  const [sup, setSup] = useState(sups[0]?.user_id ?? '')
  const [pin, setPin] = useState('')
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  async function submit(e: FormEvent) {
    e.preventDefault()
    if (!reason.trim()) return setError('A reason is required.')
    setBusy(true)
    setError(null)
    try {
      const ev = await rt.override(previous, sup, pin, reason)
      if (!ev) {
        setError('Wrong PIN.')
        setPin('')
      } else onDone(ev)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Override failed.')
      setPin('')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/70 sm:items-center" data-hid-ignore>
      <form onSubmit={submit} className="flex w-full max-w-md flex-col gap-3 rounded-t-2xl bg-slate-800 p-4 sm:rounded-2xl">
        <p className="text-xl font-bold">Supervisor override ({previous.result_code.replace('_', ' ')})</p>
        {sups.length === 0 ? (
          <p className="text-amber-300">No supervisors with a scanner PIN are configured for this event.</p>
        ) : (
          <>
            <label className="flex flex-col gap-1">
              <span className="text-sm text-slate-300">Supervisor</span>
              <select className="min-h-12 rounded-lg bg-slate-700 px-3" value={sup} onChange={(e) => setSup(e.target.value)}>
                {sups.map((x) => (
                  <option key={x.user_id} value={x.user_id}>
                    {x.name}
                  </option>
                ))}
              </select>
            </label>
            <label className="flex flex-col gap-1">
              <span className="text-sm text-slate-300">Supervisor PIN</span>
              <input type="password" inputMode="numeric" autoComplete="off" className="min-h-12 rounded-lg bg-slate-700 px-3 text-2xl tracking-widest" value={pin} onChange={(e) => setPin(e.target.value)} required />
            </label>
            <label className="flex flex-col gap-1">
              <span className="text-sm text-slate-300">Reason (required)</span>
              <textarea className="min-h-20 rounded-lg bg-slate-700 p-3" value={reason} onChange={(e) => setReason(e.target.value)} required maxLength={500} />
            </label>
          </>
        )}
        {error && <p role="alert" className="text-red-300">{error}</p>}
        <div className="flex gap-3">
          <button type="button" className="min-h-14 flex-1 rounded-xl bg-slate-600 font-bold" onClick={() => onDone(null)}>
            Cancel
          </button>
          <button disabled={busy || sups.length === 0} className="min-h-14 flex-1 rounded-xl bg-green-600 font-bold disabled:opacity-50">
            {busy ? 'Checking…' : 'Admit'}
          </button>
        </div>
      </form>
    </div>
  )
}
