<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Venue;
use App\Models\VenueZone;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class VenueController extends Controller
{
    public function index()
    {
        abort_unless(auth()->user()->can('events.manage'), 403);

        return Inertia::render('venues/index', ['venues' => Venue::with('zones')->orderBy('name')->get()]);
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
        $audit->update($venue, $this->validated($request), 'venue.updated');

        return back()->with('success', 'Venue saved.');
    }

    public function storeZone(Request $request, Venue $venue)
    {
        abort_unless($request->user()->can('events.manage'), 403);
        $venue->zones()->create($request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('venue_zones')->where('venue_id', $venue->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ]));

        return back()->with('success', 'Zone added.');
    }

    public function updateZone(Request $request, Venue $venue, VenueZone $zone)
    {
        abort_unless($request->user()->can('events.manage') && $zone->venue_id === $venue->id, 403);
        $zone->update($request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('venue_zones')->where('venue_id', $venue->id)->ignore($zone->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
        ]));

        return back()->with('success', 'Zone saved.');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'approved_capacity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
    }
}
