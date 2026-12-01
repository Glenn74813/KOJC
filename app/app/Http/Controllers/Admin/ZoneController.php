<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\EventSeating;
use App\Actions\Setup\VenueSeats;
use App\Actions\Setup\ZoneCapacity;
use App\Http\Controllers\Controller;
use App\Models\SeatGroup;
use App\Models\Venue;
use App\Models\VenueZone;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Configuration -> Venues & seating -> Zones. A zone is a seating section: numbered seats (seat records,
 * managed on the Seats tab) or free seating (just a number of seats). Every open event follows its zones.
 */
class ZoneController extends Controller
{
    public function __construct(private EventSeating $seating, private VenueSeats $seats, private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->guard($request);
        $venues = Venue::orderBy('name')->get(['id', 'name', 'approved_capacity']);
        $venueId = $request->query('venue') ?: $venues->first()?->id;

        return Inertia::render('config/seating/zones', [
            'venues' => $venues->map(fn ($v) => $v->only(['id', 'name', 'approved_capacity']) + ['allocated' => ZoneCapacity::venueAllocated($v->id)]),
            'venueId' => $venueId,
            'zones' => VenueZone::where('venue_id', $venueId)->withCount(['gates', 'seats', 'seats as blocked_count' => fn ($q) => $q->where('status', 'blocked')])
                ->orderBy('code')->get()
                ->map(fn (VenueZone $z) => $z->only(['id', 'venue_id', 'code', 'name', 'description', 'seat_numbering', 'capacity', 'gates_count', 'seats_count', 'blocked_count']) + [
                    'issued' => ZoneCapacity::maxIssued($z->id),
                    'events' => SeatGroup::where('venue_zone_id', $z->id)->whereHas('event', fn ($q) => $q->whereNotIn('status', ['closed', 'archived']))->count(),
                ]),
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);
        $venue = Venue::findOrFail($request->input('venue_id'));
        $data = $this->validated($request, $venue);
        $zone = DB::transaction(function () use ($venue, $data) {
            $numbered = $data['seat_numbering'] === 'numbered';
            $zone = $venue->zones()->create(collect($data)->except('venue_id')->all() + ['capacity' => $numbered ? 0 : $data['capacity']]);
            if ($numbered && $data['capacity'] > 0) {
                $this->seats->addRange($zone, 1, $data['capacity']); // seats 1..N, editable on the Seats tab
            }

            return $zone->fresh();
        });
        $this->audit->log('venue_zone.created', $zone, [], $zone->only(['code', 'name', 'capacity', 'seat_numbering']));
        $this->seating->syncVenue($venue);

        return back()->with('success', "Zone {$zone->code} added with ".number_format($zone->capacity).' seats. Every open event at '.$venue->name.' now has it.');
    }

    public function update(Request $request, VenueZone $zone)
    {
        $this->guard($request);
        $data = $this->validated($request, $zone->venue, $zone);
        DB::transaction(function () use ($zone, $data) {
            $oldCode = $zone->code;
            $toNumbered = $data['seat_numbering'] === 'numbered';
            $fields = collect($data)->except(['venue_id', 'capacity'])->all();
            if (! $toNumbered) {
                $fields['capacity'] = $data['capacity'];
            }
            $this->audit->update($zone, $fields, 'venue_zone.updated');
            if ($oldCode !== $zone->code) {
                // Seat labels carry the zone code ("GA-00012"); issued tickets keep the label they were printed with.
                DB::table('venue_seats')->where('venue_zone_id', $zone->id)->where('label', 'like', $oldCode.'-%')
                    ->update(['label' => DB::raw('CONCAT('.DB::getPdo()->quote($zone->code).', SUBSTRING(label, '.(strlen($oldCode) + 1).'))'), 'updated_at' => now()]);
            }
            if ($toNumbered) {
                if (! $zone->seats()->exists() && $data['capacity'] > 0) {
                    $this->seats->addRange($zone, 1, $data['capacity']); // switching to numbered: number the seats it had
                } else {
                    $this->seats->recount($zone);
                }
            }
        });
        $this->seating->syncVenue($zone->venue_id);

        return back()->with('success', "Zone {$zone->code} saved for every open event at {$zone->venue->name}.");
    }

    /** Only a zone without gates, sessions or tickets; its unused event seating and its seats go with it. */
    public function destroy(Request $request, VenueZone $zone)
    {
        $this->guard($request);
        $uses = collect([
            'gate' => $zone->gates()->count(),
            'session' => DB::table('event_sessions')->where('venue_zone_id', $zone->id)->count(),
            'ticket' => DB::table('tickets')->whereIn('seat_group_id', SeatGroup::where('venue_zone_id', $zone->id)->select('id'))->count(),
        ])->filter();
        if ($uses->isNotEmpty()) {
            $list = $uses->map(fn ($n, $what) => number_format($n).' '.$what.($n > 1 ? 's' : ''))->implode(', ');

            return back()->with('error', "Zone {$zone->code} still has {$list}. ".($uses->has('gate') ? 'Move or delete its gates first.' : 'It can\'t be deleted.'));
        }
        DB::transaction(function () use ($zone) {
            foreach (SeatGroup::where('venue_zone_id', $zone->id)->get() as $group) {
                EventSeating::deleteGroup($group);
            }
            $this->audit->log('venue_zone.deleted', $zone, $zone->only(['code', 'name', 'description', 'capacity', 'seat_numbering']));
            $zone->delete(); // seats cascade
        });
        $this->seating->syncVenue($zone->venue_id);

        return back()->with('success', "Zone {$zone->code} deleted.");
    }

    private function validated(Request $request, Venue $venue, ?VenueZone $zone = null): array
    {
        $available = max(0, $venue->approved_capacity - ZoneCapacity::venueAllocated($venue->id, $zone?->id));
        $issued = $zone ? ZoneCapacity::maxIssued($zone->id) : 0;
        // A numbered zone's seats come from its seat records unless it is new or just switching to numbered.
        $seatsFromRecords = $zone && $zone->isNumbered() && $request->input('seat_numbering') === 'numbered';

        return $request->validate([
            'venue_id' => ['required', Rule::in([$venue->id])],
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('venue_zones')->where('venue_id', $venue->id)->ignore($zone?->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'seat_numbering' => ['required', Rule::in(['numbered', 'free']), function (string $a, mixed $v, Closure $fail) use ($zone) {
                if ($zone && $v !== $zone->seat_numbering && DB::table('tickets')->whereIn('seat_group_id', SeatGroup::where('venue_zone_id', $zone->id)
                    ->whereHas('event', fn ($q) => $q->whereNotIn('status', ['closed', 'archived']))->select('id'))->where('status', 'active')->exists()) {
                    $fail('Events already issued tickets in this zone. The change applies to new events; existing events keep '
                        .($zone->isNumbered() ? 'numbered seats' : 'free seating').'.');
                }
            }],
            'capacity' => [$seatsFromRecords ? 'nullable' : 'required', 'integer', 'min:0', 'max:200000',
                function (string $a, mixed $v, Closure $fail) use ($available, $issued, $venue, $seatsFromRecords) {
                    if ($seatsFromRecords) {
                        return;
                    }
                    if ((int) $v > $available) {
                        $fail('Only '.number_format($available).' of '.$venue->name.'\'s '.number_format($venue->approved_capacity).' approved seats are left for this zone.');
                    }
                    if ((int) $v < $issued) {
                        $fail('An event already issued '.number_format($issued).' tickets in this zone.');
                    }
                }],
        ], ['code.regex' => 'Use letters, numbers, - or _ (it starts every seat label, e.g. GA-00012).'])
            + ['capacity' => (int) $request->input('capacity', 0)];
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('events.manage'), 403);
    }
}
