<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Ticket {{ $ticket->short_code }}</title>
<style>
  /* Fits 80 mm thermal receipt printers; also prints fine on A4. */
  @page { size: 80mm auto; margin: 4mm; }
  :root { color-scheme: light; }
  body { font-family: system-ui, Arial, sans-serif; color: #000; background: #fff; margin: 0; }
  .ticket { width: 72mm; margin: 0 auto; text-align: center; }
  .logo { width: 18mm; height: 18mm; }
  h1 { font-size: 14pt; margin: 2mm 0 1mm; color: #0800b5; }
  .muted { font-size: 9pt; color: #333; }
  .qr svg { width: 62mm; height: 62mm; }
  .name { font-size: 13pt; font-weight: 700; margin: 2mm 0 1mm; }
  .box { border: 2px solid #0800b5; border-radius: 3mm; padding: 2mm; margin: 2mm 0; }
  .label { font-size: 8pt; text-transform: uppercase; color: #333; }
  .big { font-size: 14pt; font-weight: 700; }
  .code { font-family: monospace; font-size: 13pt; letter-spacing: 1px; }
  .bar { width: 62mm; height: 12mm; image-rendering: pixelated; }
  .noprint { margin: 6mm auto; text-align: center; }
  .noprint button { font-size: 14pt; padding: 3mm 6mm; background: #0800b5; color: #fff; border: 0; border-radius: 2mm; }
  @media print { .noprint { display: none; } }
</style>
</head><body>
<div class="ticket">
  <img class="logo" src="/kjc-logo.png" alt="KJC">
  <h1>{{ $ticket->event->name }}</h1>
  <div class="muted">{{ $ticket->event->starts_at->timezone($tz)->format('D, M j, Y g:i A') }}</div>
  @if ($ticket->status !== 'active')
    <p class="big" style="color:#d80100">{{ strtoupper($ticket->status) }} — NOT VALID</p>
  @endif
  <div class="qr">{!! $qrSvg !!}</div>
  <div class="name">{{ $ticket->attendee->first_name }} {{ $ticket->attendee->last_name }}</div>
  <div class="box">
    <div class="label">Zone</div><div class="big">{{ $ticket->seatGroup->name }}</div>
    <div class="label">Seat</div><div class="big">{{ $ticket->seat_label ?? 'Free seating' }}</div>
    @if ($ticket->assignedGate)<div class="label">Enter at</div><div class="big">{{ $ticket->assignedGate->gate_code }} – {{ $ticket->assignedGate->name }}</div>@endif
  </div>
  <img class="bar" src="{{ $barcode }}" alt="Barcode {{ $ticket->short_code }}">
  <div class="code">{{ $ticket->short_code }}</div>
  <div class="muted">Walk-in ticket · seat group admission, not an assigned seat</div>
</div>
<div class="noprint"><button onclick="window.print()">Print again</button></div>
<script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
</body></html>
