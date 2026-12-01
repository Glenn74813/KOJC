<?php

namespace App\Actions\Setup;

use App\Models\Event;
use App\Models\EventGate;
use App\Models\Venue;

/**
 * Gates are configured on the venue (Configuration -> Venues). Each event keeps its own
 * copy in event_gates (scanners, check-ins and gate mapping use the copy). This keeps the
 * copies in step: new venue gates appear in every open event, renames / zone / type changes
 * flow through, and a gate switched off at the venue is off everywhere. An event can still
 * switch a gate off for itself.
 */
class VenueGateSync
{
    /** @return bool whether anything changed */
    public function syncEvent(Event $event): bool
    {
        $changed = false;
        $existing = EventGate::where('event_id', $event->id)->get()->keyBy('venue_gate_id');
        foreach ($event->venue->gates()->get() as $vg) {
            $copy = [
                'gate_code' => $vg->gate_code, 'name' => $vg->name, 'location_description' => $vg->location_description,
                'gate_type' => $vg->gate_type, 'venue_zone_id' => $vg->venue_zone_id, 'sort_order' => $vg->sort_order,
            ];
            $gate = $existing->get($vg->id);
            if (! $gate) {
                // A same-code gate made before gates moved to the venue: link it instead of duplicating.
                $gate = EventGate::where('event_id', $event->id)->whereNull('venue_gate_id')->where('gate_code', $vg->gate_code)->first();
            }
            if (! $gate) {
                EventGate::create($copy + ['event_id' => $event->id, 'venue_gate_id' => $vg->id, 'status' => $vg->status]);
                $changed = true;

                continue;
            }
            $copy['venue_gate_id'] = $vg->id;
            if ($vg->status !== 'active') {
                $copy['status'] = 'inactive'; // off at the venue = off for every event
            }
            $gate->fill($copy);
            if ($gate->isDirty()) {
                $gate->save();
                $changed = true;
            }
        }
        if ($changed) {
            $event->bumpConfigVersion();
        }

        return $changed;
    }

    /** Push venue gate changes to every event at the venue that is still being prepared or running. */
    public function syncVenue(Venue $venue): void
    {
        foreach ($venue->events()->whereNotIn('status', ['closed', 'archived'])->get() as $event) {
            $this->syncEvent($event);
        }
    }
}
