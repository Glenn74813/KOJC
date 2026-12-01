import { useRuntimeState } from './useRuntime'

export function GateBanner() {
  const s = useRuntimeState()
  const c = s.config
  const gate = c?.gates.find((g) => g.id === c.device.gate_id)
  return (
    <div className={`rounded-xl px-4 py-3 ${gate?.status === 'active' ? 'bg-indigo-700' : 'bg-red-800'}`}>
      <p className="text-4xl leading-none font-black" data-testid="gate-code">
        {gate ? `GATE ${gate.code}` : 'NO GATE'}
      </p>
      <p className="mt-1 truncate text-sm">
        {gate ? `${gate.name} · ${gate.type.replace('_', ' ')}${gate.status !== 'active' ? ' · INACTIVE' : ''}` : 'Ask a supervisor to assign this phone to a gate'}
      </p>
      <p className="truncate text-sm font-semibold opacity-90">{c?.event?.name ?? 'No event assigned'}</p>
    </div>
  )
}
