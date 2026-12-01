import { useEffect, useState } from 'react'
import type { HidTerminator } from '../state/settings'
import { useRuntime, useRuntimeState } from './useRuntime'

function Toggle({ label, value, onChange }: { label: string; value: boolean; onChange: (v: boolean) => void }) {
  return (
    <label className="flex min-h-14 items-center justify-between rounded-lg bg-slate-800 px-3">
      <span className="text-lg">{label}</span>
      <input type="checkbox" className="h-7 w-7" checked={value} onChange={(e) => onChange(e.target.checked)} />
    </label>
  )
}

export function SettingsScreen() {
  const rt = useRuntime()
  const s = useRuntimeState()
  const [server, setServer] = useState(s.serverUrl)
  const [backup, setBackup] = useState(s.backupServerUrl)
  const [cameras, setCameras] = useState<MediaDeviceInfo[]>([])
  const [hidText, setHidText] = useState('')
  const [hidLog, setHidLog] = useState<string[]>([])

  useEffect(() => {
    navigator.mediaDevices
      ?.enumerateDevices?.()
      .then((d) => setCameras(d.filter((x) => x.kind === 'videoinput')))
      .catch(() => undefined)
  }, [])

  return (
    <div className="flex flex-col gap-3 p-3">
      <h2 className="text-lg font-bold">Feedback</h2>
      <Toggle label="Sound" value={s.settings.sound} onChange={(v) => rt.updateSettings({ sound: v })} />
      <Toggle label="Vibration" value={s.settings.vibration} onChange={(v) => rt.updateSettings({ vibration: v })} />

      <h2 className="mt-2 text-lg font-bold">Camera</h2>
      <select className="min-h-14 rounded-lg bg-slate-800 px-3" value={s.settings.cameraId ?? ''} onChange={(e) => rt.updateSettings({ cameraId: e.target.value || null })}>
        <option value="">Back camera (default)</option>
        {cameras.map((c, i) => (
          <option key={c.deviceId || i} value={c.deviceId}>
            {c.label || `Camera ${i + 1}`}
          </option>
        ))}
      </select>

      <h2 className="mt-2 text-lg font-bold">Barcode reader (HID)</h2>
      <label className="flex min-h-14 items-center justify-between rounded-lg bg-slate-800 px-3">
        <span>Terminator key</span>
        <select className="min-h-12 rounded bg-slate-700 px-2" value={s.settings.hidTerminator} onChange={(e) => rt.updateSettings({ hidTerminator: e.target.value as HidTerminator })}>
          <option value="Enter">Enter (default)</option>
          <option value="Tab">Tab</option>
          <option value="none">None (pause)</option>
        </select>
      </label>
      <label className="flex min-h-14 items-center justify-between rounded-lg bg-slate-800 px-3">
        <span>Max gap between keys (ms)</span>
        <input type="number" min={10} max={300} className="w-24 rounded bg-slate-700 p-2" value={s.settings.hidMaxInterKeyMs} onChange={(e) => rt.updateSettings({ hidMaxInterKeyMs: Number(e.target.value) || 50 })} />
      </label>
      <div className="flex flex-col gap-2 rounded-lg bg-slate-800 p-3" data-hid-ignore>
        <span className="font-semibold">HID test — focus here and scan</span>
        <input
          className="min-h-12 rounded bg-slate-700 px-3 font-mono"
          value={hidText}
          onChange={(e) => setHidText(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter' || e.key === 'Tab') {
              e.preventDefault()
              setHidLog((l) => [`${JSON.stringify(hidText)} + ${e.key} (${hidText.length} chars)`, ...l].slice(0, 5))
              setHidText('')
            }
          }}
          placeholder="Reader output appears here"
          autoComplete="off"
        />
        {hidLog.map((l, i) => (
          <code key={i} className="text-sm break-all text-emerald-300">
            {l}
          </code>
        ))}
      </div>

      <h2 className="mt-2 text-lg font-bold">Server</h2>
      <label className="flex flex-col gap-1">
        <span className="text-sm text-slate-400">Main server URL</span>
        <input className="min-h-12 rounded-lg bg-slate-800 px-3" value={server} onChange={(e) => setServer(e.target.value)} autoCapitalize="off" inputMode="url" />
      </label>
      <label className="flex flex-col gap-1">
        <span className="text-sm text-slate-400">Backup server URL</span>
        <input className="min-h-12 rounded-lg bg-slate-800 px-3" value={backup} onChange={(e) => setBackup(e.target.value)} autoCapitalize="off" inputMode="url" placeholder="https://backup.onsite.local" />
      </label>
      <button className="min-h-12 rounded-lg bg-indigo-600 font-bold" onClick={() => rt.updateServers({ serverUrl: server, backupServerUrl: backup })}>
        Save server addresses
      </button>
      <Toggle label="Use backup server (failover)" value={s.useBackup} onChange={(v) => rt.updateServers({ useBackup: v })} />
      <p className="text-xs text-slate-500">Now using: {rt.activeServerUrl()}</p>
    </div>
  )
}
