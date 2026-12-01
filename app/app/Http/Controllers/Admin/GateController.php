<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\EventSeating;
use App\Http\Controllers\Controller;
use App\Models\EventGate;
use App\Models\Venue;
use App\Models\VenueGate;
use App\Models\VenueZone;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Configuration -> Venues & seating -> Gates. A gate belongs to one zone and admits that zone's tickets in every
 * open event at the venue (an event can switch its copy off). Moving a gate to another zone or switching it off
 * moves the "Enter at" line of affected tickets to another gate of their zone.
 */
class GateController extends Controller
{
    public function __construct(private EventSeating $seating, private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->guard($request);
        $venues = Venue::orderBy('name')->get(['id', 'name']);
        $venueId = $request->query('venue') ?: $venues->first()?->id;
        $zoneId = $request->query('zone');

        $gates = VenueGate::with('zone:id,code,name')->where('venue_id', $venueId)
            ->when($zoneId, fn ($q) => $q->where('venue_zone_id', $zoneId))->orderBy('sort_order')->get();
        $copies = EventGate::whereIn('venue_gate_id', $gates->pluck('id'))->whereHas('event', fn ($q) => $q->whereNotIn('status', ['closed', 'archived']))->get(['id', 'venue_gate_id']);
        $printed = DB::table('tickets')->whereIn('assigned_gate_id', $copies->pluck('id'))->where('status', 'active')
            ->selectRaw('assigned_gate_id, COUNT(*) as n')->groupBy('assigned_gate_id')->pluck('n', 'assigned_gate_id');

        return Inertia::render('config/seating/gates', [
            'venues' => $venues,
            'venueId' => $venueId,
            'zones' => VenueZone::where('venue_id', $venueId)->orderBy('code')->get(['id', 'code', 'name']),
            'zoneId' => $zoneId,
            'gates' => $gates->map(fn (VenueGate $g) => $g->only(['id', 'gate_code', 'name', 'location_description', 'gate_type', 'status', 'venue_zone_id', 'sort_order']) + [
                'zone' => $g->zone ? $g->zone->code.' – '.$g->zone->name : null,
                'events' => $copies->where('venue_gate_id', $g->id)->count(),
                'tickets' => (int) $copies->where('venue_gate_id', $g->id)->sum(fn ($c) => $printed[$c->id] ?? 0),
            ]),
            'gateTypes' => EventGate::TYPES,
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);
        $venue = Venue::findOrFail($request->input('venue_id'));
        $gate = $venue->gates()->create($this->validated($request, $venue) + ['sort_order' => (int) $venue->gates()->max('sort_order') + 1]);
        $this->audit->log('venue_gate.created', $gate, [], $gate->only(['gate_code', 'name', 'venue_zone_id', 'gate_type']));
        $this->seating->syncVenue($venue);

        return back()->with('success', "Gate {$gate->gate_code} added. Every open event at {$venue->name} now uses it.");
    }

    public function update(Request $request, VenueGate $gate)
    {
        $this->guard($request);
        $this->audit->update($gate, $this->validated($request, $gate->venue, $gate), 'venue_gate.updated');
        $this->seating->syncVenue($gate->venue_id);

        return back()->with('success', "Gate {$gate->gate_code} saved for every open event at {$gate->venue->name}.");
    }

    /** Only gates never used by an event (no scans, devices or tickets); otherwise switch them off. */
    public function destroy(Request $request, VenueGate $gate)
    {
        $this->guard($request);
        $copies = DB::table('event_gates')->where('venue_gate_id', $gate->id)->pluck('id');
        $used = DB::table('checkin_events')->whereIn('scanned_gate_id', $copies)->exists()
            || DB::table('scanner_device_assignments')->whereIn('gate_id', $copies)->where('status', 'active')->exists()
            || DB::table('tickets')->whereIn('assigned_gate_id', $copies)->exists();
        if ($used) {
            return back()->with('error', "Gate {$gate->gate_code} has scans, devices or tickets. Switch it off (status Inactive) instead.");
        }
        DB::transaction(function () use ($gate, $copies) {
            DB::table('seat_group_gate_access')->whereIn('gate_id', $copies)->delete();
            DB::table('event_gates')->whereIn('id', $copies)->delete();
            $this->audit->log('venue_gate.deleted', $gate, $gate->only(['gate_code', 'name']));
            $gate->delete();
        });
        $this->seating->syncVenue($gate->venue_id);

        return back()->with('success', "Gate {$gate->gate_code} deleted.");
    }

    private function validated(Request $request, Venue $venue, ?VenueGate $gate = null): array
    {
        return $request->validate([
            'venue_id' => ['required', Rule::in([$venue->id])],
            'gate_code' => ['required', 'string', 'max:30', Rule::unique('venue_gates')->where('venue_id', $venue->id)->ignore($gate?->id)],
            'name' => ['required', 'string', 'max:120'],
            'location_description' => ['nullable', 'string', 'max:255'],
            'gate_type' => ['required', Rule::in(EventGate::TYPES)],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'venue_zone_id' => ['required', Rule::exists('venue_zones', 'id')->where('venue_id', $venue->id)],
        ], ['venue_zone_id.required' => 'Choose the zone this gate admits.']);
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('gates.manage'), 403);
    }
}
