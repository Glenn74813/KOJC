<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\ZoneCapacity;
use App\Http\Controllers\Controller;
use App\Models\Venue;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** Configuration -> Venues & seating -> Venues. */
class VenueController extends Controller
{
    public function index(Request $request)
    {
        $this->guard($request);

        return Inertia::render('config/seating/venues', [
            'venues' => Venue::withCount(['zones', 'gates', 'events'])->orderBy('name')->get()
                ->map(fn (Venue $v) => $v->only(['id', 'name', 'address', 'approved_capacity', 'zones_count', 'gates_count', 'events_count']) + [
                    'allocated' => ZoneCapacity::venueAllocated($v->id),
                ]),
        ]);
    }

    public function store(Request $request, AuditLogger $audit)
    {
        $this->guard($request);
        $venue = Venue::create($this->validated($request));
        $audit->log('venue.created', $venue);

        return to_route('config.zones', ['venue' => $venue->id])->with('success', "Venue {$venue->name} created. Next: add its zones.");
    }

    public function update(Request $request, Venue $venue, AuditLogger $audit)
    {
        $this->guard($request);
        $audit->update($venue, $this->validated($request, $venue), 'venue.updated');

        return back()->with('success', 'Venue saved.');
    }

    /** Only a venue no event uses; its zones, seats and gates go with it. */
    public function destroy(Request $request, Venue $venue, AuditLogger $audit)
    {
        $this->guard($request);
        if ($venue->events()->exists()) {
            return back()->with('error', "{$venue->name} is used by {$venue->events()->count()} event(s), so it can't be deleted.");
        }
        DB::transaction(function () use ($venue, $audit) {
            $audit->log('venue.deleted', $venue, $venue->only(['name', 'address', 'approved_capacity']));
            $venue->gates()->delete();
            $venue->zones()->delete(); // seats cascade
            $venue->delete();
        });

        return back()->with('success', "Venue {$venue->name} deleted.");
    }

    private function validated(Request $request, ?Venue $venue = null): array
    {
        $zonesTotal = $venue ? ZoneCapacity::venueAllocated($venue->id) : 0;

        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'approved_capacity' => ['required', 'integer', 'min:'.max(1, $zonesTotal), 'max:1000000'],
        ], ['approved_capacity.min' => 'The zones of this venue already hold '.number_format($zonesTotal).' seats. Reduce zone seats first.']);
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('events.manage'), 403);
    }
}
