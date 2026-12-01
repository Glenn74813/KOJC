<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\EventSeating;
use App\Http\Controllers\Controller;
use App\Models\EventGate;
use App\Models\Gate;
use App\Models\Venue;
use App\Models\VenueGate;
use App\Models\VenueZone;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Configuration -> Venues & seating -> Gate assignment. A gate from the master list (Configuration -> Gates) is
 * assigned to one zone of a venue and admits that zone's tickets in every open event there (an event can switch
 * its copy off). Each gate at most once per venue. Moving a gate to another zone or switching it off moves the
 * "Enter at" line of affected tickets to another gate of their zone.
 */
class GateAssignmentController extends Controller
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

        $assigned = VenueGate::where('venue_id', $venueId)->pluck('gate_id');

        return Inertia::render('config/seating/gate-assignments', [
            'venues' => $venues,
            'venueId' => $venueId,
            'zones' => VenueZone::where('venue_id', $venueId)->orderBy('code')->get(['id', 'code', 'name']),
            'zoneId' => $zoneId,
            'gates' => $gates->map(fn (VenueGate $g) => $g->only(['id', 'gate_id', 'gate_code', 'name', 'location_description', 'gate_type', 'status', 'venue_zone_id', 'sort_order']) + [
                'zone' => $g->zone ? $g->zone->code.' – '.$g->zone->name : null,
                'events' => $copies->where('venue_gate_id', $g->id)->count(),
                'tickets' => (int) $copies->where('venue_gate_id', $g->id)->sum(fn ($c) => $printed[$c->id] ?? 0),
            ]),
            // the master list: what can still be assigned at this venue
            'catalog' => Gate::orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'gate_type'])
                ->map(fn (Gate $g) => $g->only(['id', 'code', 'name', 'gate_type']) + ['assigned' => $assigned->contains($g->id)]),
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);
        $venue = Venue::findOrFail($request->input('venue_id'));
        $data = $this->validated($request, $venue);
        $master = Gate::findOrFail($data['gate_id']);
        $gate = $venue->gates()->create($data + [
            'gate_code' => $master->code, 'name' => $master->name, 'gate_type' => $master->gate_type, 'sort_order' => $master->sort_order,
        ]);
        $this->audit->log('venue_gate.created', $gate, [], $gate->only(['gate_code', 'venue_zone_id', 'location_description']));
        $this->seating->syncVenue($venue);

        return back()->with('success', "Gate {$gate->gate_code} assigned. Every open event at {$venue->name} now uses it.");
    }

    public function update(Request $request, VenueGate $gate)
    {
        $this->guard($request);
        $this->audit->update($gate, collect($this->validated($request, $gate->venue, $gate))->except('gate_id')->all(), 'venue_gate.updated');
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
            return back()->with('error', "Gate {$gate->gate_code} has scans, devices or tickets at this venue. Switch it off (status Inactive) instead.");
        }
        DB::transaction(function () use ($gate, $copies) {
            DB::table('seat_group_gate_access')->whereIn('gate_id', $copies)->delete();
            DB::table('event_gates')->whereIn('id', $copies)->delete();
            $this->audit->log('venue_gate.unassigned', $gate, $gate->only(['gate_code', 'name']));
            $gate->delete();
        });
        $this->seating->syncVenue($gate->venue_id);

        return back()->with('success', "Gate {$gate->gate_code} removed from {$gate->venue->name}. It stays in the gate list.");
    }

    private function validated(Request $request, Venue $venue, ?VenueGate $gate = null): array
    {
        return $request->validate([
            'venue_id' => ['required', Rule::in([$venue->id])],
            // only gates of the master list, each once per venue (fixed once assigned)
            'gate_id' => [$gate ? 'nullable' : 'required', Rule::exists('gates', 'id'),
                Rule::unique('venue_gates', 'gate_id')->where('venue_id', $venue->id)->ignore($gate?->id)],
            'location_description' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'venue_zone_id' => ['required', Rule::exists('venue_zones', 'id')->where('venue_id', $venue->id)],
        ], [
            'venue_zone_id.required' => 'Choose the zone this gate admits.',
            'gate_id.required' => 'Choose a gate from the gate list.',
            'gate_id.unique' => 'That gate is already assigned at this venue.',
        ]);
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('gates.manage'), 403);
    }
}
