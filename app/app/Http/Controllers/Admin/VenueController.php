<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\VenueGateSync;
use App\Actions\Setup\ZoneCapacity;
use App\Http\Controllers\Controller;
use App\Models\EventGate;
use App\Models\Venue;
use App\Models\VenueGate;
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

        $venues = Venue::with(['zones' => fn ($q) => $q->orderBy('code'), 'gates.zone:id,code,name'])->orderBy('name')->get()->map(function (Venue $v) {
            $zones = $v->zones->map(fn (VenueZone $z) => $z->only(['id', 'code', 'name', 'description', 'capacity']) + [
                'used' => ZoneCapacity::maxEventUsage($z->id),
                'gates' => DB::table('venue_gates')->where('venue_zone_id', $z->id)->count(),
            ]);

            return $v->only(['id', 'name', 'address', 'approved_capacity']) + [
                'zones' => $zones,
                'gates' => $v->gates->map(fn (VenueGate $g) => $g->only(['id', 'gate_code', 'name', 'location_description', 'gate_type', 'status', 'venue_zone_id']) + [
                    'zone' => $g->zone ? $g->zone->code.' – '.$g->zone->name : null,
                    'events' => DB::table('event_gates')->where('venue_gate_id', $g->id)->count(),
                ]),
                'allocated' => (int) $zones->sum('capacity'),
            ];
        });

        return Inertia::render('venues/index', ['venues' => $venues, 'gateTypes' => EventGate::TYPES]);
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
            'gate' => DB::table('venue_gates')->where('venue_zone_id', $zone->id)->count(),
            'seating plan group' => DB::table('seating_plan_groups')->where('venue_zone_id', $zone->id)->count(),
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

    public function storeGate(Request $request, Venue $venue, AuditLogger $audit, VenueGateSync $sync)
    {
        abort_unless($request->user()->can('gates.manage'), 403);
        $gate = $venue->gates()->create($this->gateData($request, $venue) + ['sort_order' => (int) $venue->gates()->max('sort_order') + 1]);
        $audit->log('venue_gate.created', $gate, [], $gate->only(['gate_code', 'name', 'venue_zone_id', 'gate_type']));
        $sync->syncVenue($venue);

        return back()->with('success', "Gate {$gate->gate_code} added. It is now available in every open event at {$venue->name}.");
    }

    public function updateGate(Request $request, Venue $venue, VenueGate $gate, AuditLogger $audit, VenueGateSync $sync)
    {
        abort_unless($request->user()->can('gates.manage') && $gate->venue_id === $venue->id, 403);
        $audit->update($gate, $this->gateData($request, $venue, $gate), 'venue_gate.updated');
        $sync->syncVenue($venue);

        return back()->with('success', "Gate {$gate->gate_code} saved for all open events at {$venue->name}.");
    }

    /** Only gates never used by an event (no check-ins, devices or mappings) can be deleted; otherwise switch them off. */
    public function destroyGate(Request $request, Venue $venue, VenueGate $gate, AuditLogger $audit)
    {
        abort_unless($request->user()->can('gates.manage') && $gate->venue_id === $venue->id, 403);
        $eventGateIds = DB::table('event_gates')->where('venue_gate_id', $gate->id)->pluck('id');
        $used = DB::table('checkin_events')->whereIn('scanned_gate_id', $eventGateIds)->exists()
            || DB::table('scanner_device_assignments')->whereIn('gate_id', $eventGateIds)->exists()
            || DB::table('seat_group_gate_access')->whereIn('gate_id', $eventGateIds)->exists()
            || DB::table('seating_plan_group_gates')->where('venue_gate_id', $gate->id)->exists();
        if ($used) {
            return back()->with('error', "Gate {$gate->gate_code} is used by events, devices or seating plans. Switch it off (status Inactive) instead.");
        }
        DB::transaction(function () use ($gate, $eventGateIds, $audit) {
            DB::table('event_gates')->whereIn('id', $eventGateIds)->delete();
            $audit->log('venue_gate.deleted', $gate, $gate->only(['gate_code', 'name']));
            $gate->delete();
        });

        return back()->with('success', "Gate {$gate->gate_code} deleted.");
    }

    private function gateData(Request $request, Venue $venue, ?VenueGate $gate = null): array
    {
        return $request->validate([
            'gate_code' => ['required', 'string', 'max:30', Rule::unique('venue_gates')->where('venue_id', $venue->id)->ignore($gate?->id)],
            'name' => ['required', 'string', 'max:120'],
            'location_description' => ['nullable', 'string', 'max:255'],
            'gate_type' => ['required', Rule::in(EventGate::TYPES)],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'venue_zone_id' => ['required', Rule::exists('venue_zones', 'id')->where('venue_id', $venue->id),
                function (string $attr, mixed $value, Closure $fail) use ($gate) {
                    if (! $gate || $value === $gate->venue_zone_id) {
                        return;
                    }
                    // A gate admits one zone: it can't move while seat groups of its old zone use it.
                    $inUse = DB::table('seat_group_gate_access as a')->join('event_gates as g', 'g.id', '=', 'a.gate_id')
                        ->join('seat_groups as s', 's.id', '=', 'a.seat_group_id')->join('events as e', 'e.id', '=', 's.event_id')
                        ->where('g.venue_gate_id', $gate->id)->where('s.venue_zone_id', '!=', $value)
                        ->whereNotIn('e.status', ['closed', 'archived'])
                        ->where(fn ($q) => $q->whereNull('a.effective_until')->orWhere('a.effective_until', '>', now()))->exists()
                        || DB::table('seating_plan_group_gates as pg')->join('seating_plan_groups as g', 'g.id', '=', 'pg.seating_plan_group_id')
                            ->where('pg.venue_gate_id', $gate->id)->where('g.venue_zone_id', '!=', $value)->exists();
                    if ($inUse) {
                        $fail('Seat groups of the current zone use this gate (in an event or seating plan). Remove those mappings first.');
                    }
                }],
        ], ['venue_zone_id.required' => 'Choose the zone this gate serves.']);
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
