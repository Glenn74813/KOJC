import { useEffect } from 'react'
import { RESULT_LABELS, ResultCode } from '../core/resultCodes'
import type { ValidationResult } from '../core/validate'
import { gateLabel } from '../core/validate'
import { fmtDateTime } from './format'

export function resultColor(code: ResultCode): string {
  switch (code) {
    case ResultCode.VALID:
    case ResultCode.REENTRY_OK:
    case ResultCode.OVERRIDE_ADMITTED:
      return 'bg-green-600'
    case ResultCode.WRONG_GATE:
      return 'bg-amber-500 text-black'
    case ResultCode.DUPLICATE:
      return 'bg-orange-600'
    case ResultCode.EXIT_OK:
      return 'bg-blue-600'
    default:
      return 'bg-red-700'
  }
}

interface Props {
  result: ValidationResult
  onDismiss: () => void
  onOverride?: () => void
  autoDismissMs?: number
}

export function ResultOverlay({ result, onDismiss, onOverride, autoDismissMs = 2000 }: Props) {
  const d = result.decision
  const canOverride = !!onOverride && !!result.event && (d.resultCode === ResultCode.WRONG_GATE || d.resultCode === ResultCode.DUPLICATE)
  // Wrong gate / duplicate stay up longer so staff can read the instruction or call a supervisor.
  const ms = canOverride ? autoDismissMs * 3 : autoDismissMs
  useEffect(() => {
    const t = setTimeout(onDismiss, ms)
    return () => clearTimeout(t)
  }, [onDismiss, ms, result])

  return (
    <div
      role="alertdialog"
      aria-label={RESULT_LABELS[d.resultCode]}
      data-result={d.resultCode}
      onClick={onDismiss}
      className={`fixed inset-0 z-40 flex flex-col items-center justify-center gap-4 p-6 text-center text-white ${resultColor(d.resultCode)}`}
    >
      <p className="text-4xl leading-tight font-black">{RESULT_LABELS[d.resultCode]}</p>
      {d.ticket?.name && <p className="text-2xl font-semibold">{d.ticket.name}</p>}
      {d.seatGroup && (
        <p className="text-xl">
          Zone: <b>{d.seatGroup.code}</b> {d.seatGroup.name !== d.seatGroup.code ? `— ${d.seatGroup.name}` : ''}
        </p>
      )}
      {d.ticket?.seat && (
        <p className="text-3xl font-black" data-testid="seat">
          Seat {d.ticket.seat}
        </p>
      )}
      <p className="text-2xl font-bold">{d.message}</p>
      {d.resultCode === ResultCode.DUPLICATE && d.firstAdmitted && (
        <p className="text-xl">
          First admitted {fmtDateTime(d.firstAdmitted.at)}
          {d.firstAdmitted.gate ? ` at ${gateLabel(d.firstAdmitted.gate)}` : d.firstAdmitted.deviceId ? ' (by another device)' : ''}
        </p>
      )}
      {canOverride && (
        <button
          className="mt-4 min-h-14 rounded-xl bg-black/70 px-6 text-xl font-bold text-white"
          onClick={(e) => {
            e.stopPropagation()
            onOverride!()
          }}
        >
          Supervisor override…
        </button>
      )}
      <p className="text-sm opacity-80">Tap to continue</p>
    </div>
  )
}
