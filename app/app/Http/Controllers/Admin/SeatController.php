<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\EventSeating;
use App\Actions\Setup\VenueSeats;
use App\Actions\Setup\ZoneCapacity;
use App\Http\Controllers\Controller;
use App\Models\Venue;
use App\Models\VenueSeat;
use App\Models\VenueZone;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Configuration -> Venues & seating -> Seats: the numbered seats of a zone. Seats are added as ranges,
 * edited one by one (label, blocked with a reason) and blocked, unblocked or deleted in bulk.
 * A seat held by an active ticket of an open event can't be blocked or deleted.
 */
class SeatController extends Controller
{
    public function __construct(private VenueSeats $seats, private EventSeating $seating, private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->guard($request);
        $venues = Venue::orderBy('name')->get(['id', 'name', 'approved_capacity']);
        $venueId = $request->query('venue') ?: $venues->first()?->id;
        $zones = VenueZone::where('venue_id', $venueId)->orderBy('code')->get(['id', 'code', 'name', 'seat_numbering', 'capacity']);
        $zone = $zones->firstWhere('id', $request->query('zone')) ?? $zones->firstWhere('seat_numbering', 'numbered') ?? $zones->first();
        $q = trim((string) $request->query('q'));
        $status = $request->query('status');

        $page = $zone && $zone->seat_numbering === 'numbered'
            ? VenueSeat::where('venue_zone_id', $zone->id)
                ->when($q !== '', fn ($w) => ctype_digit($q) ? $w->where('number', (int) $q) : $w->where('label', 'like', '%'.$q.'%'))
                ->when(in_array($status, ['available', 'blocked'], true), fn ($w) => $w->where('status', $status))
                ->orderBy('number')->paginate(100)->withQueryString()
            : null;
        if ($page) {
            $holders = VenueSeats::holders($page->pluck('id')->all());
            $page->through(fn (VenueSeat $s) => $s->only(['id', 'number', 'label', 'status', 'block_reason']) + ['held_by' => $holders[$s->id] ?? []]);
        }

        return Inertia::render('config/seating/seats', [
            'venues' => $venues->map->only(['id', 'name']),
            'venueId' => $venueId,
            'zones' => $zones,
            'zone' => $zone ? $zone->only(['id', 'code', 'name', 'seat_numbering', 'capacity']) + [
                'total' => VenueSeat::where('venue_zone_id', $zone->id)->count(),
                'blocked' => VenueSeat::where('venue_zone_id', $zone->id)->where('status', 'blocked')->count(),
                'max_number' => (int) VenueSeat::where('venue_zone_id', $zone->id)->max('number'),
                'left_in_venue' => max(0, Venue::find($venueId)->approved_capacity - ZoneCapacity::venueAllocated($venueId)),
            ] : null,
            'seats' => $page,
            'filters' => ['q' => $q, 'status' => $status],
        ]);
    }

    /** Add a range of seat numbers (existing numbers are skipped). */
    public function store(Request $request)
    {
        $this->guard($request);
        $zone = $this->numberedZone($request);
        $left = max(0, $zone->venue->approved_capacity - ZoneCapacity::venueAllocated($zone->venue_id));
        $data = $request->validate([
            'from' => ['required', 'integer', 'min:1', 'max:999999'],
            'to' => ['required', 'integer', 'gte:from', 'max:999999', function (string $a, mixed $v, Closure $fail) use ($request, $zone, $left) {
                $new = ((int) $v - (int) $request->input('from') + 1)
                    - VenueSeat::where('venue_zone_id', $zone->id)->whereBetween('number', [(int) $request->input('from'), (int) $v])->count();
                if ($new > $left) {
                    $fail('That adds '.number_format($new).' seats, but only '.number_format($left).' of the venue\'s approved seats are left.');
                }
                if ((int) $v - (int) $request->input('from') >= 200000) {
                    $fail('Add at most 200,000 seats at a time.');
                }
            }],
        ]);
        $n = DB::transaction(fn () => $this->seats->addRange($zone, (int) $data['from'], (int) $data['to']));
        $this->audit->log('venue_seats.added', $zone, [], ['from' => $data['from'], 'to' => $data['to'], 'created' => $n]);
        $this->seating->syncVenue($zone->venue_id);

        return back()->with('success', number_format($n).' seat(s) added to '.$zone->code.'.'.($n < $data['to'] - $data['from'] + 1 ? ' Numbers that already existed were skipped.' : ''));
    }

    public function update(Request $request, VenueSeat $seat)
    {
        $this->guard($request);
        // Labels are printed on tickets and searched in capitals: one label, one seat, in the whole venue.
        $request->merge(['label' => strtoupper(trim((string) $request->input('label')))]);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:40', Rule::unique('venue_seats', 'label')
                ->where(fn ($q) => $q->whereIn('venue_zone_id', VenueZone::where('venue_id', $seat->zone->venue_id)->select('id')))
                ->ignore($seat->id)],
            'status' => ['required', Rule::in(['available', 'blocked'])],
            'block_reason' => ['nullable', 'required_if:status,blocked', 'string', 'max:255'],
        ], [
            'block_reason.required_if' => 'Say why the seat is blocked (e.g. broken chair).',
            'label.unique' => 'Another seat in this venue already has that label.',
        ]);
        if ($data['status'] === 'blocked' && ($held = VenueSeats::holders([$seat->id])[$seat->id] ?? null)) {
            return back()->with('error', "Seat {$seat->label} is on a ticket (".implode(', ', $held).'). Move that ticket to another seat or zone first.');
        }
        if ($data['status'] === 'available') {
            $data['block_reason'] = null;
            if ($seat->status === 'blocked' && $this->seatsLeft($seat->zone) < 1) {
                return back()->with('error', 'The venue\'s approved seats are all in use; unblocking this seat would exceed them.');
            }
        }
        $this->audit->update($seat, $data, 'venue_seat.updated');
        $this->afterChange($seat->zone);

        return back()->with('success', "Seat {$seat->label} saved.");
    }

    public function destroy(Request $request, VenueSeat $seat)
    {
        $this->guard($request);
        if ($held = VenueSeats::holders([$seat->id])[$seat->id] ?? null) {
            return back()->with('error', "Seat {$seat->label} is on a ticket (".implode(', ', $held).') and can\'t be deleted.');
        }
        $zone = $seat->zone;
        $this->audit->log('venue_seat.deleted', $seat, $seat->only(['number', 'label']));
        $seat->delete();
        $this->afterChange($zone);

        return back()->with('success', "Seat {$seat->label} deleted.");
    }

    /** Block, unblock or delete seats from..to. Seats on tickets of open events are skipped and reported. */
    public function bulk(Request $request)
    {
        $this->guard($request);
        $zone = $this->numberedZone($request);
        $data = $request->validate([
            'from' => ['required', 'integer', 'min:1'],
            'to' => ['required', 'integer', 'gte:from'],
            'action' => ['required', Rule::in(['block', 'unblock', 'delete'])],
            'reason' => ['nullable', 'required_if:action,block', 'string', 'max:255'],
        ], ['reason.required_if' => 'Say why the seats are blocked.']);
        $ids = VenueSeat::where('venue_zone_id', $zone->id)->whereBetween('number', [$data['from'], $data['to']])->pluck('id')->all();
        $held = array_keys(VenueSeats::holders($ids));
        $target = array_values(array_diff($ids, $held));
        if ($data['action'] === 'unblock') {
            $unblocking = VenueSeat::whereIn('id', $target)->where('status', 'blocked')->count();
            if ($unblocking > $this->seatsLeft($zone)) {
                return back()->with('error', 'Unblocking '.number_format($unblocking).' seats would exceed the venue\'s approved seats (only '.number_format($this->seatsLeft($zone)).' left).');
            }
        }
        DB::transaction(function () use ($data, $target) {
            foreach (array_chunk($target, 2000) as $chunk) {
                $q = DB::table('venue_seats')->whereIn('id', $chunk);
                match ($data['action']) {
                    'block' => $q->update(['status' => 'blocked', 'block_reason' => $data['reason'], 'updated_at' => now(), 'row_version' => DB::raw('row_version + 1')]),
                    'unblock' => $q->update(['status' => 'available', 'block_reason' => null, 'updated_at' => now(), 'row_version' => DB::raw('row_version + 1')]),
                    'delete' => $q->delete(),
                };
            }
        });
        $this->audit->log("venue_seats.{$data['action']}", $zone, [], ['from' => $data['from'], 'to' => $data['to'], 'seats' => count($target), 'skipped' => count($held)], $data['reason'] ?? null);
        $this->afterChange($zone);
        $verb = ['block' => 'blocked', 'unblock' => 'unblocked', 'delete' => 'deleted'][$data['action']];

        return back()->with(count($target) ? 'success' : 'error', number_format(count($target))." seat(s) {$verb}."
            .($held ? ' '.number_format(count($held)).' seat(s) on tickets were skipped.' : ''));
    }

    private function seatsLeft(VenueZone $zone): int
    {
        return max(0, $zone->venue->approved_capacity - ZoneCapacity::venueAllocated($zone->venue_id));
    }

    private function afterChange(VenueZone $zone): void
    {
        $this->seats->recount($zone->fresh());
        $this->seating->syncVenue($zone->venue_id);
    }

    private function numberedZone(Request $request): VenueZone
    {
        $zone = VenueZone::findOrFail($request->input('zone_id'));
        abort_unless($zone->isNumbered(), 422, 'This zone is free seating. Switch it to numbered seats on the Zones tab first.');

        return $zone;
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('events.manage'), 403);
    }
}
