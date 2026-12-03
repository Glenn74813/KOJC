import { useState } from 'react'
import { RESULT_LABELS, ResultCode } from '../core/resultCodes'
import type { ValidationResult } from '../core/validate'
import type { GroupMember } from '../state/runtime'

export interface GroupOutcome {
  ticketId: string
  result: ValidationResult
}

interface Props {
  members: GroupMember[]
  /** the phone was suspended: nobody may be admitted */
  suspended?: boolean
  /** admits the chosen people (each checked again); returns what happened to each */
  onProceed: (ticketIds: string[]) => Promise<GroupOutcome[]>
  onCancel: () => void
}

/**
 * Shown after scanning a group's ticket: everyone in the group, so the attendant can check each person's ID.
 * People who can enter are ticked; untick anyone who is not here. Proceed admits the ticked people; the others
 * can come in later by scanning the same group ticket again.
 */
export function GroupCheck({ members, suspended = false, onProceed, onCancel }: Props) {
  const [chosen, setChosen] = useState<Set<string>>(() => new Set(members.filter((m) => m.result.decision.admitted).map((m) => m.ticket.id)))
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState<GroupOutcome[] | null>(null)
  const zone = members[0]?.result.decision.seatGroup
  const ready = members.filter((m) => m.result.decision.admitted).length

  if (done !== null) {
    const admitted = done.filter((o) => o.result.decision.admitted).length
    const refused = done.filter((o) => !o.result.decision.admitted)
    const name = (id: string) => members.find((m) => m.ticket.id === id)?.ticket.name ?? id
    // green: everyone chosen entered; amber: some were refused just now; red: nobody entered
    const tone = admitted === 0 ? 'bg-red-700' : refused.length ? 'bg-amber-500 text-black' : 'bg-green-600'
    return (
      <div
        role="alertdialog"
        aria-label={admitted ? 'Group admitted' : 'Nobody admitted'}
        data-admitted={admitted}
        onClick={onCancel}
        className={`fixed inset-0 z-40 flex flex-col items-center justify-center gap-4 p-6 text-center text-white ${tone}`}
      >
        <p className="text-4xl leading-tight font-black">{admitted === 0 ? 'Nobody admitted' : refused.length ? 'Some not admitted' : 'Group admitted'}</p>
        <p className="text-2xl font-semibold">
          {admitted} of {members.length} {members.length === 1 ? 'person' : 'people'} entered
        </p>
        {suspended && done.length === 0 && <p className="text-xl font-bold">This phone is suspended. Call a supervisor.</p>}
        {refused.length > 0 && (
          <ul className="space-y-1 text-lg">
            {refused.map((o) => (
              <li key={o.ticketId}>
                <b>{name(o.ticketId)}</b>: {RESULT_LABELS[o.result.decision.resultCode]}
              </li>
            ))}
          </ul>
        )}
        <p className="text-sm opacity-80">Tap or scan the next ticket to continue</p>
      </div>
    )
  }

  const toggle = (id: string) =>
    setChosen((s) => {
      const next = new Set(s)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })

  return (
    <div role="dialog" aria-label="Group ticket" className="fixed inset-0 z-40 flex flex-col bg-slate-900 text-slate-100">
      <div className="bg-[#0800b5] p-4">
        <p className="text-2xl font-black">Group ticket — {members.length} people</p>
        <p className="text-sm text-slate-200">
          {zone ? `Zone ${zone.code}${zone.name !== zone.code ? ` — ${zone.name}` : ''}. ` : ''}Check each person&apos;s ID. Untick anyone who is not
          here.
        </p>
      </div>
      <ul className="flex-1 divide-y divide-slate-700 overflow-y-auto">
        {members.map(({ ticket, result }) => {
          const ok = result.decision.admitted
          const inside = result.decision.resultCode === ResultCode.DUPLICATE
          return (
            <li key={ticket.id}>
              <label className={`flex min-h-16 items-center gap-4 px-4 py-2 ${ok ? '' : 'opacity-60'}`}>
                <input
                  type="checkbox"
                  className="size-7 shrink-0"
                  disabled={!ok || busy}
                  checked={chosen.has(ticket.id)}
                  onChange={() => toggle(ticket.id)}
                  aria-label={`Admit ${ticket.name}`}
                />
                <span className="flex-1">
                  <span className="block text-lg font-semibold">
                    {ticket.name}
                    {ticket.groupLeader ? <span className="ml-2 text-xs font-normal text-slate-400">(ticket holder)</span> : null}
                  </span>
                  <span className={`block text-sm ${ok ? 'text-green-400' : inside ? 'text-orange-400' : 'text-red-400'}`}>
                    {ok ? 'Ready to enter' : inside ? 'Already inside' : RESULT_LABELS[result.decision.resultCode]}
                  </span>
                </span>
                {ticket.seat && <span className="text-lg font-black">Seat {ticket.seat}</span>}
              </label>
            </li>
          )
        })}
      </ul>
      <div className="grid grid-cols-3 gap-2 border-t border-slate-700 p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
        <button className="min-h-14 rounded-xl bg-slate-700 text-lg font-bold" disabled={busy} onClick={onCancel}>
          Cancel
        </button>
        <button
          className="col-span-2 min-h-14 rounded-xl bg-green-600 text-lg font-black disabled:opacity-50"
          disabled={busy || chosen.size === 0 || suspended}
          onClick={async () => {
            setBusy(true)
            try {
              setDone(await onProceed([...chosen]))
            } finally {
              setBusy(false)
            }
          }}
        >
          {suspended ? 'Phone suspended' : busy ? 'Admitting…' : `Proceed — admit ${chosen.size} of ${ready}`}
        </button>
      </div>
    </div>
  )
}
