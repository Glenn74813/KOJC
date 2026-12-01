<?php

namespace App\Actions\Setup;

use App\Models\Event;
use App\Models\RegistrationForm;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
use App\Models\SeatingPlan;
use App\Models\TicketType;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Copies a seating plan (seat groups, gate mapping, ticket types) into an event.
 * The event then owns its copy: later edits to the plan don't touch it, and edits
 * to the event don't touch the plan. Only allowed before any ticket is issued.
 */
class SeatingPlanApplier
{
    public function __construct(private VenueGateSync $gates, private AuditLogger $audit) {}

    public function apply(Event $event, SeatingPlan $plan): void
    {
        if ($plan->venue_id !== $event->venue_id) {
            throw new InvalidArgumentException('That seating plan is for another venue.');
        }
        if ($event->tickets()->exists()) {
            throw new InvalidArgumentException('Tickets were already issued for this event, so its seating can no longer be replaced. Edit the event\'s own seat groups instead.');
        }

        DB::transaction(function () use ($event, $plan) {
            $this->gates->syncEvent($event);
            $eventGates = $event->gates()->get()->keyBy('venue_gate_id');

            // Replace the event's current seating (no tickets exist, so nothing depends on it).
            $oldGroups = SeatGroup::where('event_id', $event->id)->pluck('id');
            SeatGroupGateAccess::whereIn('seat_group_id', $oldGroups)->delete();
            RegistrationForm::where('event_id', $event->id)->update(['ticket_type_id' => null]);
            TicketType::where('event_id', $event->id)->delete();
            SeatGroup::whereIn('id', $oldGroups)->delete();

            $map = [];
            foreach ($plan->groups()->with('gates')->get() as $pg) {
                $group = SeatGroup::create([
                    'event_id' => $event->id, 'venue_zone_id' => $pg->venue_zone_id, 'code' => $pg->code, 'name' => $pg->name,
                    'color' => $pg->color, 'capacity' => $pg->capacity, 'allow_walkin' => $pg->allow_walkin, 'sort_order' => $pg->sort_order,
                ]);
                $map[$pg->id] = $group->id;
                foreach ($pg->gates as $pgg) {
                    if ($gate = $eventGates->get($pgg->venue_gate_id)) {
                        SeatGroupGateAccess::create(['seat_group_id' => $group->id, 'gate_id' => $gate->id, 'is_primary' => $pgg->is_primary]);
                    }
                }
            }
            $regular = null;
            foreach ($plan->ticketTypes()->get() as $pt) {
                $type = TicketType::create([
                    'event_id' => $event->id, 'code' => $pt->code, 'name' => $pt->name, 'is_walkin' => $pt->is_walkin,
                    'reentry_allowed' => $pt->reentry_allowed, 'max_per_registration' => $pt->max_per_registration,
                    'default_seat_group_id' => $pt->default_group_id ? ($map[$pt->default_group_id] ?? null) : null,
                ]);
                $regular ??= $pt->is_walkin ? null : $type;
            }
            if ($regular) {
                RegistrationForm::where('event_id', $event->id)->update(['ticket_type_id' => $regular->id]);
            }
            $event->update(['seating_plan_id' => $plan->id]);
            $event->bumpConfigVersion();
            $this->audit->log('event.seating_plan_applied', $event, [], ['seating_plan' => $plan->name], null, $event->id);
        });
    }
}
