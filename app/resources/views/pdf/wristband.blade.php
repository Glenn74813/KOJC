<!doctype html>
<html><head><meta charset="utf-8"><style>
@page { margin: 4px; }
body { font-family: DejaVu Sans, sans-serif; font-size: 9px; }
.page { page-break-after: always; }
.page:last-child { page-break-after: auto; }
td { vertical-align: middle; padding: 0 6px; }
</style></head><body>
@foreach ($items as $item)
@php($t = $item['ticket'])
<div class="page"><table><tr>
  <td><img src="{{ $item['qr'] }}" style="width: 60px; height: 60px;"></td>
  <td><b>{{ $t->event->name }}</b><br>{{ $t->attendee->first_name }} {{ $t->attendee->last_name }}</td>
  <td><b>{{ $t->seatGroup->name }}</b>@if ($t->seat_label) · Seat {{ $t->seat_label }}@endif@if ($t->assignedGate)<br>Gate {{ $t->assignedGate->gate_code }}@endif</td>
  <td><img src="{{ $item['barcode'] }}" style="height: 30px;"><br>{{ $t->short_code }}</td>
</tr></table></div>
@endforeach
</body></html>
