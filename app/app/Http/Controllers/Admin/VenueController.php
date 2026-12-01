<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\ZoneCapacity;
use App\Http\Controllers\Controller;
use App\Models\Venue;
use App\Models\VenueZone;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Venues and their zones. Seats per zone are set here (and only here):
 * the zones of a venue may not add up to more than its approved capacity.
 */
class VenueController extends Controller
{
    public function index()
    {
        abort_unless(auth()->user()->can('events.manage'), 403);

        $venues = Venue::with(['zones' => fn ($q) => $q->orderBy('code')])->orderBy('name')->get()->map(function (Venue $v) {
            $zones = $v->zones->map(fn (VenueZone $z) => $z->only(['id', 'code', 'name', 'description', 'capacity']) + [
                'used' => ZoneCapacity::maxEventUsage($z->id),
                'gates' => DB::table('event_gates')->where('venue_zone_id', $z->id)->count(),
            ]);

            return $v->only(['id', 'name', 'address', 'approved_capacity']) + [
                'zones' => $zones,
                'allocated' => (int) $zones->sum('capacity'),
            ];
        });

        return Inertia::render('venues/index', ['venues' => $venues]);
    }

    public function store(Request $request, AuditLogger $audit)
    {
        abort_unless($request->user()->can('events.manage'), 403);
        $venue = Venue::create($this->validated($request));
        $audit->log('venue.created', $venue);

        return back()->with('success', 'Venue created.');
    }

    public function update(Request $request, Venue $venue, AuditLogger $audit)
    {
        abort_unless($request->user()->can('events.manage'), 403);
        $audit->update($venue, $this->validated($request, $venue), 'venue.updated');

        return back()->with('success', 'Venue saved.');
    }

    public function storeZone(Request $request, Venue $venue, AuditLogger $audit)
    {
        abort_unless($request->user()->can('events.manage'), 403);
        $zone = $venue->zones()->create($this->zoneData($request, $venue));
        $audit->log('venue_zone.created', $zone, [], $zone->only(['code', 'name', 'capacity']));

        return back()->with('success', 'Zone added.');
    }

    public function updateZone(Request $request, Venue $venue, VenueZone $zone, AuditLogger $audit)
    {
        abort_unless($request->user()->can('events.manage') && $zone->venue_id === $venue->id, 403);
        $audit->update($zone, $this->zoneData($request, $venue, $zone), 'venue_zone.updated');

        return back()->with('success', 'Zone saved.');
    }

    /** Only unused zones can be deleted, so no gate, seat group or session silently loses its zone. */
    public function destroyZone(Request $request, Venue $venue, VenueZone $zone, AuditLogger $audit)
    {
        abort_unless($request->user()->can('events.manage') && $zone->venue_id === $venue->id, 403);
        $uses = collect([
            'gate' => DB::table('event_gates')->where('venue_zone_id', $zone->id)->count(),
            'seat group' => DB::table('seat_groups')->where('venue_zone_id', $zone->id)->count(),
            'session' => DB::table('event_sessions')->where('venue_zone_id', $zone->id)->count(),
        ])->filter();
        if ($uses->isNotEmpty()) {
            $list = $uses->map(fn ($n, $what) => $n.' '.$what.($n > 1 ? 's' : ''))->implode(', ');

            return back()->with('error', "Zone {$zone->code} is still used by {$list}. Move them to another zone first.");
        }
        $audit->log('venue_zone.deleted', $zone, $zone->only(['code', 'name', 'description', 'capacity']));
        $zone->delete();

        return back()->with('success', "Zone {$zone->code} deleted.");
    }

    private function validated(Request $request, ?Venue $venue = null): array
    {
        $zonesTotal = $venue ? ZoneCapacity::venueAllocated($venue->id) : 0;

        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'approved_capacity' => ['required', 'integer', 'min:'.max(1, $zonesTotal), 'max:1000000'],
        ], ['approved_capacity.min' => "The zones of this venue already hold {$zonesTotal} seats. Reduce zone seats first."]);
    }

    private function zoneData(Request $request, Venue $venue, ?VenueZone $zone = null): array
    {
        $others = ZoneCapacity::venueAllocated($venue->id, $zone?->id);
        $available = max(0, $venue->approved_capacity - $others);
        $used = $zone ? ZoneCapacity::maxEventUsage($zone->id) : 0;

        return $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('venue_zones')->where('venue_id', $venue->id)->ignore($zone?->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'capacity' => ['required', 'integer', 'min:0', function (string $attr, mixed $value, Closure $fail) use ($available, $used, $venue) {
                if ((int) $value > $available) {
                    $fail("Only {$available} of the venue's ".number_format($venue->approved_capacity).' approved seats are left for this zone.');
                }
                if ((int) $value < $used) {
                    $fail("Seat groups already use {$used} seats of this zone. Reduce them first.");
                }
            }],
        ]);
    }
}
