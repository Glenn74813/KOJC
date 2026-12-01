<!doctype html>
<html><head><meta charset="utf-8"><style>
@page { margin: 8px; }
body { font-family: DejaVu Sans, sans-serif; font-size: 8px; }
.page { page-break-after: always; }
.page:last-child { page-break-after: auto; }
td { vertical-align: top; }
.name { font-size: 12px; font-weight: bold; }
</style></head><body>
@foreach ($items as $item)
@php($t = $item['ticket'])
<div class="page"><table width="100%"><tr>
  <td width="45%"><img src="{{ $item['qr'] }}" style="width: 100px; height: 100px;"></td>
  <td>
    <div><img src="{{ $logo }}" style="width: 26px; height: 26px; vertical-align: middle;"> <b>{{ $t->event->name }}</b></div>
    <div class="name" style="margin-top:6px">{{ $t->attendee->first_name }}<br>{{ $t->attendee->last_name }}</div>
    <div style="margin-top:6px">{{ $t->seatGroup->name }}@if ($t->seat_label) · Seat {{ $t->seat_label }}@endif</div>
    @if ($t->assignedGate)<div>Gate {{ $t->assignedGate->gate_code }}</div>@endif
    <div style="margin-top:6px">{{ $t->short_code }}</div>
  </td>
</tr></table></div>
@endforeach
</body></html>
