import { useState, type FormEvent } from 'react'
import { sha256Hex } from '../core/encoding'
import { normalizePhPhone } from '../core/phone'
import type { LocalTicket } from '../core/types'
import { searchTicketsByName, searchTicketsByPhoneHash } from '../db/tickets'
import { useRuntime, useRuntimeState } from './useRuntime'

/** Lookup by name substring or phone (salted hash), then validate as manual_lookup. */
export function LookupScreen({ onPick }: { onPick: (t: LocalTicket) => void }) {
  const rt = useRuntime()
  const s = useRuntimeState()
  const [q, setQ] = useState('')
  const [results, setResults] = useState<LocalTicket[] | null>(null)
  const [busy, setBusy] = useState(false)

  async function search(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    try {
      const phone = normalizePhPhone(q)
      const salt = s.config?.event?.phone_salt
      if (phone && salt) setResults(await searchTicketsByPhoneHash(await sha256Hex(salt + phone), rt.db))
      else setResults(await searchTicketsByName(q, 50, rt.db))
    } finally {
      setBusy(false)
    }
  }

  const sg = (id: string | null) => s.config?.seat_groups.find((x) => x.id === id)

  return (
    <div className="flex flex-col gap-3 p-3" data-hid-ignore>
      <form onSubmit={search} className="flex gap-2">
        <input
          value={q}
          onChange={(e) => setQ(e.target.value)}
          placeholder="Name or mobile (09…)"
          className="min-h-14 flex-1 rounded-lg bg-slate-800 px-3 text-lg"
          autoComplete="off"
        />
        <button disabled={busy} className="min-h-14 rounded-lg bg-[#0800b5] px-5 font-bold">
          Search
        </button>
      </form>
      {results && results.length === 0 && <p className="text-slate-400">No matching tickets in the downloaded list.</p>}
      <ul className="flex flex-col gap-2">
        {results?.map((t) => (
          <li key={t.id}>
            <button className="flex min-h-16 w-full flex-col items-start rounded-lg bg-slate-800 p-3 text-left" onClick={() => onPick(t)}>
              <span className="text-lg font-semibold">{t.name || '(no name)'}</span>
              <span className="text-sm text-slate-400">
                {t.maskedPhone ?? 'no phone'} · {sg(t.seatGroupId)?.code ?? '?'}{t.seat ? ` seat ${t.seat}` : ''} · {t.shortCode ?? ''} · {t.status}
              </span>
            </button>
          </li>
        ))}
      </ul>
    </div>
  )
}
