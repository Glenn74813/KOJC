import { useState } from 'react'
import { fmtDateTime, fmtTime } from './format'
import { useRuntime, useRuntimeState } from './useRuntime'
import { useOnlineStatus } from '../sync/useOnlineStatus'

function Row({ k, v, warn }: { k: string; v: React.ReactNode; warn?: boolean }) {
  return (
    <div className="flex justify-between gap-3 border-b border-slate-800 py-2">
      <span className="text-slate-400">{k}</span>
      <span className={`text-right font-semibold break-all ${warn ? 'text-amber-400' : ''}`}>{v}</span>
    </div>
  )
}

export function StatusScreen() {
  const rt = useRuntime()
  const s = useRuntimeState()
  const online = useOnlineStatus()
  const [busy, setBusy] = useState(false)
  const c = s.config
  const leaseExpired = s.leaseExpiresAt !== null && rt.now() > s.leaseExpiresAt
  const dl = s.sync.download

  async function run(fn: () => Promise<void>) {
    setBusy(true)
    try {
      await fn()
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="flex flex-col gap-3 p-3">
      <div className="rounded-xl bg-slate-800 p-3">
        <Row k="Network" v={online ? 'available' : 'offline'} warn={!online} />
        <Row k="Server" v={s.sync.reachable === null ? 'not tried' : s.sync.reachable ? 'reachable' : 'unreachable'} warn={s.sync.reachable === false} />
        <Row k="Using" v={rt.activeServerUrl() + (s.useBackup ? ' (backup)' : '')} />
        <Row k="Unsynced scans" v={s.sync.pending} warn={s.sync.pending > 0} />
        <Row k="Last successful sync" v={fmtTime(s.sync.lastSyncAt)} />
        <Row k="Last upload" v={fmtTime(s.sync.lastUploadAt)} />
        <Row k="Tickets on phone" v={s.sync.ticketCount.toLocaleString()} />
        {dl && !dl.done && <Row k="Downloading" v={`${dl.loaded.toLocaleString()} tickets…`} />}
        <Row k="Config version" v={c?.event?.config_version ?? '—'} />
        <Row k="Config signature" v={s.bundleVerified ? 'verified' : 'not verified (no bundle key)'} warn={!s.bundleVerified} />
        <Row k="Lease expires" v={fmtDateTime(s.leaseExpiresAt)} warn={leaseExpired} />
        <Row k="Clock offset" v={`${Math.round(s.clockOffsetMs / 1000)} s`} warn={s.sync.clockWarning} />
        <Row k="Device" v={c?.device.name ?? '—'} />
        <Row k="Device ID" v={s.deviceId ?? '—'} />
        <Row k="Event" v={c?.event?.name ?? '—'} />
        {s.sync.lastError && <Row k="Last error" v={s.sync.lastError} warn />}
      </div>
      {s.sync.clockWarning && <p className="rounded-lg bg-amber-900 p-3">The phone clock looks wrong. Set date/time to automatic.</p>}
      <button disabled={busy} className="min-h-14 rounded-xl bg-indigo-600 text-lg font-bold disabled:opacity-50" onClick={() => run(() => rt.engine.syncNow())}>
        Sync now
      </button>
      <button disabled={busy} className="min-h-14 rounded-xl bg-slate-600 text-lg font-bold disabled:opacity-50" onClick={() => run(() => rt.engine.forceResync())}>
        Force full re-sync
      </button>
    </div>
  )
}
