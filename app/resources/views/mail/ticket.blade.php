<!doctype html>
<html><body style="font-family: Arial, sans-serif; color: #111; max-width: 480px; margin: 0 auto;">
  <p style="text-align:center"><img src="{{ $message->embedData($logoPng, 'kjc-logo.png', 'image/png') }}" alt="KJC" width="72" height="72"></p>
  <h2 style="color:#0800b5">{{ $ticket->event->name }}</h2>
  <p>Hi {{ $ticket->attendee->first_name }}, here is your ticket. Show this QR code at the gate.</p>
  <p style="text-align:center"><img src="{{ $message->embedData($qrPng, 'ticket-qr.png', 'image/png') }}" alt="Ticket QR code" width="240" height="240"></p>
  <table style="width:100%; border-collapse: collapse;">
    <tr><td>Zone</td><td><b>{{ $ticket->seatGroup->name }}</b></td></tr>
    <tr><td>Seat</td><td><b>{{ $ticket->seat_label ?? 'Free seating' }}</b></td></tr>
    @if ($ticket->assignedGate)<tr><td>Enter at</td><td><b>{{ $ticket->assignedGate->gate_code }} – {{ $ticket->assignedGate->name }}</b></td></tr>@endif
    <tr><td>When</td><td>{{ $ticket->event->starts_at->timezone($tz)->format('D, M j, Y g:i A') }}</td></tr>
    <tr><td>Ticket code</td><td>{{ $ticket->short_code }}</td></tr>
  </table>
  <p style="text-align:center"><img src="{{ $message->embedData($barcodePng, 'ticket-barcode.png', 'image/png') }}" alt="Barcode {{ $ticket->short_code }}" width="280" height="56" style="image-rendering: pixelated"></p>
  <p style="color:#555; font-size: 12px;">A printable PDF is attached. Tip: take a screenshot — mobile data is often unavailable inside the arena. Do not share this code; only the first scan is admitted.</p>
</body></html>
