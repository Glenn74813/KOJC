<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<link rel="icon" type="image/png" href="/kjc-logo.png">
<title>Ticket – {{ $ticket->event->name }}</title>
<style>
body { font-family: system-ui, sans-serif; margin: 0; background: #0800b5; color: #f8fafc; }
.card { max-width: 380px; margin: 16px auto; background: #fff; border-top: 6px solid #fdfb02; color: #111; border-radius: 16px; padding: 20px; text-align: center; }
.qr svg { width: 100%; height: auto; }
.label { color: #64748b; font-size: 12px; text-transform: uppercase; margin-top: 10px; }
.value { font-size: 20px; font-weight: 700; }
.status { padding: 8px; border-radius: 8px; background: #fee2e2; color: #d80100; font-weight: 700; }
.tip { font-size: 13px; color: #475569; margin-top: 14px; }
.bar { display: block; width: 100%; max-width: 320px; height: 64px; margin: 10px auto 0; image-rendering: pixelated; }
</style></head><body>
<div class="card">
  <img src="/kjc-logo.png" alt="KJC" width="64" height="64" style="display:block;margin:0 auto 6px">
  <div style="font-weight:700; font-size:18px">{{ $ticket->event->name }}</div>
  <div style="color:#64748b">{{ $ticket->event->starts_at->timezone($tz)->format('D, M j, Y g:i A') }}</div>
  @if ($ticket->status !== 'active')
    <p class="status">This ticket is {{ strtoupper($ticket->status) }} and will not be admitted.</p>
  @else
    <div class="qr">{!! $qrSvg !!}</div>
  @endif
  @if ($group)
    <div class="value" style="margin-top:6px">Group ticket – admits {{ $group->count() }} {{ $group->count() === 1 ? 'person' : 'people' }}</div>
    <div class="label">Zone</div><div class="value">{{ $ticket->seatGroup->name }}</div>
    <table style="width:100%; margin-top:8px; border-collapse:collapse; text-align:left; font-size:14px">
      @foreach ($group as $member)
        <tr style="border-top:1px solid #e2e8f0">
          <td style="padding:4px 0">{{ $member->attendee->first_name }} {{ $member->attendee->last_name }}{{ $member->attendee_id === $ticket->attendee_id ? ' (leader)' : '' }}</td>
          <td style="padding:4px 0; text-align:right; font-weight:600">{{ $member->seat_label ?? '' }}</td>
        </tr>
      @endforeach
    </table>
    <p class="tip">Everyone in the group enters together with this one QR. Bring a valid ID for each person.</p>
  @else
    <div class="value" style="margin-top:6px">{{ $ticket->attendee->first_name }} {{ $ticket->attendee->last_name }}</div>
    <div class="label">Zone</div><div class="value">{{ $ticket->seatGroup->name }}</div>
    <div class="label">Seat</div><div class="value">{{ $ticket->seat_label ?? 'Free seating' }}</div>
  @endif
  @if ($ticket->assignedGate)<div class="label">Enter at</div><div class="value">{{ $ticket->assignedGate->gate_code }} – {{ $ticket->assignedGate->name }}</div>@endif
  @if ($ticket->status === 'active')<img class="bar" src="{{ $barcode }}" alt="Barcode {{ $ticket->short_code }}">@endif
  <div class="label">Ticket code</div><div style="font-family: monospace; font-size: 18px">{{ $ticket->short_code }}</div>
  <p class="tip">Take a screenshot now — mobile data may not work inside the arena.</p>
</div>
</body></html>
