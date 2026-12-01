import { useEffect, useState } from 'react'
import { useOnlineStatus } from '../sync/useOnlineStatus'
import { ago } from './format'
import { useRuntimeState } from './useRuntime'

/** Always-visible: server reachability, unsynced count and last successful sync. */
export function SyncStrip() {
  const s = useRuntimeState()
  const online = useOnlineStatus()
  const [, tick] = useState(0)
  useEffect(() => {
    const t = setInterval(() => tick((x) => x + 1), 5000)
    return () => clearInterval(t)
  }, [])
  const reachable = s.sync.reachable
  const label = !online ? 'OFFLINE' : reachable === false ? 'SERVER UNREACHABLE' : reachable ? 'SERVER OK' : 'CONNECTING…'
  const color = !online || reachable === false ? 'bg-amber-600' : reachable ? 'bg-emerald-700' : 'bg-slate-600'
  return (
    <div className="grid grid-cols-3 gap-1 text-center text-xs font-semibold" data-testid="sync-strip">
      <div className={`rounded-md px-1 py-2 ${color}`}>{label}</div>
      <div className={`rounded-md px-1 py-2 ${s.sync.pending > 0 ? 'bg-orange-700' : 'bg-slate-700'}`}>
        <span className="text-base font-black">{s.sync.pending}</span> unsynced
      </div>
      <div className="rounded-md bg-slate-700 px-1 py-2">Synced {ago(s.sync.lastSyncAt)}</div>
    </div>
  )
}
