<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\EventSeating;
use App\Actions\Setup\RemoveVenueGate;
use App\Http\Controllers\Controller;
use App\Models\EventGate;
use App\Models\Gate;
use App\Models\VenueGate;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Configuration -> Gates: the master list. Venues assign these gates to their zones (Venues & seating ->
 * Gate assignment); only listed gates can be assigned. Renaming a gate here renames it everywhere.
 */
class GateCatalogController extends Controller
{
    public function __construct(private AuditLogger $audit, private EventSeating $seating) {}

    public function index(Request $request)
    {
        $this->guard($request);

        return Inertia::render('config/gates', [
            'gates' => Gate::with('assignments.venue:id,name', 'assignments.zone:id,code')->orderBy('sort_order')->orderBy('code')->get()
                ->map(fn (Gate $g) => $g->only(['id', 'code', 'name', 'gate_type', 'description']) + [
                    'venues' => $g->assignments->map(fn (VenueGate $a) => $a->venue->name.($a->zone ? ' ('.$a->zone->code.')' : ''))->values(),
                ]),
            'gateTypes' => EventGate::TYPES,
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);
        $gate = Gate::create($this->validated($request) + ['sort_order' => (int) Gate::max('sort_order') + 1]);
        $this->audit->log('gate.created', $gate, [], $gate->only(['code', 'name', 'gate_type']));

        return back()->with('success', "Gate {$gate->code} added. Assign it to a venue zone in Venues & seating → Gate assignment.");
    }

    public function update(Request $request, Gate $gate)
    {
        $this->guard($request);
        $data = $this->validated($request, $gate);
        DB::transaction(function () use ($gate, $data) {
            $this->audit->update($gate, $data, 'gate.updated');
            // venue assignments carry the gate's code, name and type
            VenueGate::where('gate_id', $gate->id)->get()->each(fn (VenueGate $vg) => $vg->update([
                'gate_code' => $gate->code, 'name' => $gate->name, 'gate_type' => $gate->gate_type,
            ]));
        });
        foreach (VenueGate::where('gate_id', $gate->id)->distinct()->pluck('venue_id') as $venueId) {
            $this->seating->syncVenue($venueId);
        }

        return back()->with('success', "Gate {$gate->code} saved everywhere it is assigned.");
    }

    /** Only a gate no venue uses; unassign it first. */
    /** Deletes a gate from the list, first removing it from every venue (tickets move to another gate of their zone). */
    public function destroy(Request $request, Gate $gate, RemoveVenueGate $remover)
    {
        $this->guard($request);
        $assignments = $gate->assignments()->with('venue:id,name', 'zone:id,code,name')->get();
        foreach ($assignments as $vg) {
            if ($why = $remover->blocker($vg)) {
                return back()->with('error', "Gate {$gate->code} was not deleted. {$why}");
            }
        }
        $moved = $assignments->sum(fn ($vg) => $remover->remove($vg));
        $this->audit->log('gate.deleted', $gate, $gate->only(['code', 'name', 'gate_type']));
        $gate->delete();

        return back()->with('success', "Gate {$gate->code} deleted".($assignments->isNotEmpty() ? ' and removed from '.$assignments->pluck('venue.name')->unique()->implode(', ') : '').'.'
            .($moved ? " {$moved} ticket(s) now show another gate of their zone; resend them in Registrations → Tickets if they were already sent." : ''));
    }

    private function validated(Request $request, ?Gate $gate = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('gates', 'code')->ignore($gate?->id)],
            'name' => ['required', 'string', 'max:120'],
            'gate_type' => ['required', Rule::in(EventGate::TYPES)],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('gates.manage'), 403);
    }
}
