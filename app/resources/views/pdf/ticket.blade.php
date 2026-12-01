<!doctype html>
<html><head><meta charset="utf-8"><style>
@page { margin: 14px; }
body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
.page { page-break-after: always; text-align: center; }
.page:last-child { page-break-after: auto; }
h1 { font-size: 13px; margin: 0 0 4px; color: #0800b5; }
.name { font-size: 15px; font-weight: bold; margin: 6px 0 2px; }
.box { border: 2px solid #0800b5; border-radius: 6px; padding: 6px; margin-top: 6px; }
.big { font-size: 16px; font-weight: bold; color: #0800b5; }
.muted { color: #555; }
</style></head><body>
@foreach ($items as $item)
@php($t = $item['ticket'])
<div class="page">
  <img src="{{ $logo }}" style="width: 44px; height: 44px;">
  <h1>{{ $t->event->name }}</h1>
  <div class="muted">{{ $t->event->starts_at->timezone($tz)->format('D, M j, Y g:i A') }}</div>
  <img src="{{ $item['qr'] }}" style="width: 190px; height: 190px; margin-top: 6px;">
  <div class="name">{{ $t->attendee->first_name }} {{ $t->attendee->last_name }}</div>
  <div class="box">
    <div class="muted">ZONE</div><div class="big">{{ $t->seatGroup->name }}</div>
    <div class="muted" style="margin-top:4px">SEAT</div><div class="big">{{ $t->seat_label ?? 'Free seating' }}</div>
    @if ($t->assignedGate)<div class="muted" style="margin-top:4px">ENTER AT</div><div class="big">{{ $t->assignedGate->gate_code }} – {{ $t->assignedGate->name }}</div>@endif
  </div>
  <img src="{{ $item['barcode'] }}" style="height: 34px; margin-top: 8px;">
  <div>{{ $t->short_code }}</div>
  <div class="muted" style="margin-top:4px">{{ $t->seat_label ? 'Your seat is reserved for you.' : 'Free seating: sit anywhere in your zone.' }} Do not share this code.</div>
</div>
@endforeach
</body></html>
