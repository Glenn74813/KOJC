import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { ResultCode, type InputMethod } from './core/resultCodes'
import type { CheckinEvent, LocalTicket } from './core/types'
import type { ValidationInput, ValidationResult } from './core/validate'
import { playFeedback, unlockAudio } from './input/feedback'
import { createHidListener } from './input/hid'
import { createInputRouter } from './input/router'
import { getRuntime, type GroupMember, type ScannerRuntime } from './state/runtime'
import { EnrollScreen } from './ui/EnrollScreen'
import { GroupCheck } from './ui/GroupCheck'
import { LookupScreen } from './ui/LookupScreen'
import { OverrideModal } from './ui/OverrideModal'
import { ResultOverlay } from './ui/ResultOverlay'
import { ScanScreen } from './ui/ScanScreen'
import { SettingsScreen } from './ui/SettingsScreen'
import { StatusScreen } from './ui/StatusScreen'
import { RuntimeContext, useRuntimeState } from './ui/useRuntime'

type Tab = 'scan' | 'lookup' | 'status' | 'settings'

export default function App({ runtime }: { runtime?: ScannerRuntime }) {
  const rt = useMemo(() => runtime ?? getRuntime(), [runtime])
  useEffect(() => {
    if (rt.getState().phase === 'loading') void rt.load()
  }, [rt])
  return (
    <RuntimeContext.Provider value={rt}>
      <Shell rt={rt} />
    </RuntimeContext.Provider>
  )
}

function Shell({ rt }: { rt: ScannerRuntime }) {
  const s = useRuntimeState()
  if (s.phase === 'loading') {
    return <div className="flex h-full items-center justify-center text-slate-400">Loading…</div>
  }
  return (
    <div className="flex h-full flex-col text-slate-100">
      <header className="flex items-center justify-between border-b-4 border-[#fdfb02] bg-[#0800b5] px-4 py-2">
        <h1 className="flex items-center gap-2 text-lg font-semibold">
          <img src="/kjc-logo.png" alt="KJC" className="size-8" />
          KOJC Scanner
        </h1>
        {s.phase === 'enrolled' && <span className="text-xs text-slate-400">{s.config?.device.name ?? ''}</span>}
      </header>
      {/* An unenrolled device never renders the scanner. */}
      {s.phase === 'enrolled' ? <Enrolled rt={rt} /> : <EnrollScreen />}
    </div>
  )
}

function Enrolled({ rt }: { rt: ScannerRuntime }) {
  const s = useRuntimeState()
  const [tab, setTab] = useState<Tab>('scan')
  const [result, setResult] = useState<ValidationResult | null>(null)
  const [overrideFor, setOverrideFor] = useState<ValidationResult | null>(null)
  const [group, setGroup] = useState<GroupMember[] | null>(null)
  const groupOpen = useRef(false) // set at once (not after render), so no scan slips in while the list opens
  const groupDone = useRef(false) // the list shows its result: a new scan closes it and goes ahead
  const [groupFinished, setGroupFinished] = useState(false) // same, for rendering: the camera runs again
  const groupInput = useRef<ValidationInput | null>(null) // the code that opened the list (still held up to the camera)
  const busy = useRef(false)
  const stateRef = useRef(s)
  useLayoutEffect(() => {
    stateRef.current = s
  })

  const closeGroup = useCallback(() => {
    groupOpen.current = false
    groupDone.current = false
    groupInput.current = null
    setGroupFinished(false)
    setGroup(null)
  }, [])

  const submit = useCallback(
    async (input: ValidationInput, method: InputMethod) => {
      const st = stateRef.current
      if (busy.current || st.suspended) return
      if (groupOpen.current) {
        if (typeof input === 'string' && input === groupInput.current) return // the group's own QR, still in view
        if (!groupDone.current) {
          // the group list waits for Proceed or Cancel: say so with the error sound instead of ignoring the scan
          playFeedback(ResultCode.DENIED_UNKNOWN, st.settings)
          return
        }
        closeGroup()
      }
      busy.current = true
      try {
        // A group's ticket opens the group list (ID check, then Proceed); nothing is recorded until then.
        // Individuals, and groups where nobody can enter, get the normal result.
        const scanned = await rt.check(input, method)
        const exit = await rt.groupExit(scanned, method)
        if (exit) {
          playFeedback(exit.decision.resultCode, st.settings)
          setResult(exit)
          return
        }
        const members = await rt.groupCheck(scanned)
        if (members) {
          groupOpen.current = true
          groupDone.current = false
          groupInput.current = input
          setGroup(members)
          return
        }
        const r = await rt.submit(input, method)
        playFeedback(r.decision.resultCode, st.settings)
        setResult(r)
      } catch (e) {
        console.error(e)
      } finally {
        busy.current = false
      }
    },
    [rt, closeGroup],
  )

  const repeatMs = Math.min(Math.max((s.config?.event?.duplicate_window_seconds ?? 3) * 1000, 2000), 5000)
  const router = useMemo(() => createInputRouter((raw, m) => void submit(raw, m), { repeatMs }), [submit, repeatMs])

  // Global HID keyboard-wedge listener (all screens).
  useEffect(() => {
    const l = createHidListener({
      onScan: (text) => {
        setTab('scan')
        router.fromHid(text)
      },
      terminator: s.settings.hidTerminator,
      maxInterKeyMs: s.settings.hidMaxInterKeyMs,
    })
    return () => l.stop()
  }, [router, s.settings.hidTerminator, s.settings.hidMaxInterKeyMs])

  const dismiss = useCallback(() => setResult(null), [])
  const leaseExpired = s.leaseExpiresAt === null || rt.now() > s.leaseExpiresAt

  return (
    <>
      <main className="flex-1 overflow-y-auto pb-20" onPointerDown={unlockAudio}>
        {tab === 'scan' && <ScanScreen router={router} paused={!!result || !!overrideFor || (!!group && !groupFinished)} leaseExpired={leaseExpired} />}
        {tab === 'lookup' && (
          <LookupScreen
            onPick={(t: LocalTicket) => {
              setTab('scan')
              void submit({ ticketId: t.id }, 'manual_lookup')
            }}
          />
        )}
        {tab === 'status' && <StatusScreen />}
        {tab === 'settings' && <SettingsScreen />}
      </main>
      <nav className="fixed inset-x-0 bottom-0 z-30 grid grid-cols-4 border-t border-slate-700 bg-slate-900 pb-[env(safe-area-inset-bottom)]">
        {(['scan', 'lookup', 'status', 'settings'] as Tab[]).map((t) => (
          <button key={t} onClick={() => setTab(t)} className={`relative min-h-16 text-sm font-bold capitalize ${tab === t ? 'bg-slate-700 text-white' : 'text-slate-400'}`}>
            {t}
            {t === 'status' && s.sync.pending > 0 && <span className="absolute top-1 right-2 rounded-full bg-orange-600 px-1.5 text-xs text-white">{s.sync.pending}</span>}
          </button>
        ))}
      </nav>
      {group && (
        <GroupCheck
          members={group}
          suspended={s.suspended}
          onCancel={closeGroup}
          onProceed={async (ids) => {
            // Each person is checked again now: someone may have entered elsewhere, or the lease ended meanwhile.
            const results = []
            for (const id of ids) {
              if (stateRef.current.suspended) break // suspended while the list was open: nobody else is admitted
              const r = await rt.submit({ ticketId: id }, 'group_list')
              results.push({ ticketId: id, result: r })
            }
            const admitted = results.filter((x) => x.result.decision.admitted).length
            playFeedback(admitted ? ResultCode.VALID : (results[0]?.result.decision.resultCode ?? ResultCode.DENIED_UNKNOWN), s.settings)
            groupDone.current = true
            setGroupFinished(true)
            return results
          }}
        />
      )}
      {result && !overrideFor && (
        <ResultOverlay
          result={result}
          onDismiss={dismiss}
          onOverride={() => {
            setOverrideFor(result)
            setResult(null)
          }}
        />
      )}
      {overrideFor?.event && (
        <OverrideModal
          previous={overrideFor.event}
          onDone={(ev: CheckinEvent | null) => {
            const prev = overrideFor
            setOverrideFor(null)
            if (ev) {
              playFeedback(ev.result_code, s.settings)
              setResult({
                decision: { ...prev.decision, resultCode: ev.result_code, admitted: true, message: 'Admitted by supervisor override.' },
                event: ev,
              })
            }
          }}
        />
      )}
    </>
  )
}

