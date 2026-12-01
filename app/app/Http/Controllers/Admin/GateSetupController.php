<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\GateAccessManager;
use App\Actions\Setup\SeatingPlanApplier;
use App\Actions\Setup\VenueGateSync;
use App\Actions\Setup\ZoneCapacity;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SeatGroupRequest;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
use App\Models\SeatingPlan;
use App\Models\TicketType;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

/** Gates, seat groups, gate access mapping and ticket types for one event. */
class GateSetupController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Event $event, VenueGateSync $sync)
    {
        $this->authorize('view', $event);
        if (! in_array($event->status, ['closed', 'archived'], true)) {
            $sync->syncEvent($event);
        }
        $now = now();
        $ticketStats = DB::table('tickets')->where('event_id', $event->id)
            ->selectRaw("seat_group_id, SUM(status = 'active') as active, SUM(status <> 'active') as inactive")
            ->groupBy('seat_group_id')->get()->keyBy('seat_group_id');
        $checkedIn = DB::table('ticket_admissions as a')->join('tickets as t', 't.id', '=', 'a.ticket_id')
            ->where('a.event_id', $event->id)->where('a.admit_count', '>', 0)
            ->selectRaw('t.seat_group_id, COUNT(*) as n')->groupBy('t.seat_group_id')->pluck('n', 'seat_group_id');

        $gates = $event->gates()->with(['zone:id,name', 'assignments' => fn ($q) => $q->where('status', 'active')->with('device:id,name,status', 'staff:id,name')])->get()
            ->map(fn ($g) => array_merge($g->toArray(), [
                // Seat groups that use this gate now (empty = the gate is free / unassigned).
                'used_by' => GateAccessManager::activeUsers($g)->map(fn ($a) => ['id' => $a->seatGroup->id, 'name' => $a->seatGroup->name])->unique('id')->values(),
            ]));
        $groups = $event->seatGroups()->with(['access' => fn ($q) => $q->with('gate:id,gate_code,name,status')->orderByDesc('created_at')])->get()
            ->map(function (SeatGroup $g) use ($ticketStats, $checkedIn, $now) {
                $active = (int) ($ticketStats[$g->id]->active ?? 0);

                // array_merge, not +: toArray() already has an 'access' key that must be replaced.
                return array_merge($g->toArray(), [
                    'issued' => $active,
                    'voided' => (int) ($ticketStats[$g->id]->inactive ?? 0),
                    'checked_in' => (int) ($checkedIn[$g->id] ?? 0),
                    'remaining' => max(0, $g->capacity - $g->allocated_count),
                    'access' => $g->access->map(fn ($a) => $a->toArray() + [
                        'active' => (! $a->effective_from || $a->effective_from <= $now) && (! $a->effective_until || $a->effective_until > $now),
                        'temporary' => $a->effective_until !== null && $a->effective_until > $now,
                    ]),
                ]);
            });

        return Inertia::render('events/setup', [
            'event' => $event->only(['id', 'name', 'slug', 'approved_capacity', 'config_version', 'capacity_override', 'status']),
            'gates' => $gates,
            'seatGroups' => $groups,
            'ticketTypes' => $event->ticketTypes()->with('defaultSeatGroup:id,name')->get(),
            'zones' => $event->venue->zones()->orderBy('code')->get(['id', 'code', 'name', 'capacity'])
                ->map(fn ($z) => $z->toArray() + ['used' => ZoneCapacity::eventUsage($z->id, $event->id)]),
            'venue' => $event->venue->only(['id', 'name', 'approved_capacity']),
            'plans' => SeatingPlan::where('venue_id', $event->venue_id)->orderBy('name')->get(['id', 'name']),
            'currentPlan' => $event->seatingPlan?->only(['id', 'name']),
            'hasTickets' => $event->tickets()->exists(),
            'gateTypes' => EventGate::TYPES,
            'configuredCapacity' => $event->configuredCapacity(),
        ]);
    }

    /** Gates are configured on the venue; an event can only switch its copy of a gate on or off. */
    public function toggleGate(Request $request, Event $event, EventGate $gate)
    {
        $this->authorize('configureGates', $event);
        abort_unless($gate->event_id === $event->id, 404);
        $status = $request->validate(['status' => ['required', Rule::in(['active', 'inactive'])]])['status'];
        if ($status === 'active' && $gate->venueGate && $gate->venueGate->status !== 'active') {
            return back()->with('error', "Gate {$gate->gate_code} is switched off for the whole venue (Configuration → Venues).");
        }
        $this->audit->update($gate, ['status' => $status], 'gate.'.($status === 'active' ? 'enabled' : 'disabled'), $request->input('reason'));
        $event->bumpConfigVersion();

        return back()->with('success', "Gate {$gate->gate_code} is ".($status === 'active' ? 'on' : 'off').' for this event.');
    }

    /** Copy a seating plan (seat groups, gate mapping, ticket types) into this event. */
    public function applyPlan(Request $request, Event $event, SeatingPlanApplier $applier)
    {
        $this->authorize('configureGates', $event);
        $plan = SeatingPlan::where('venue_id', $event->venue_id)->findOrFail($request->validate(['seating_plan_id' => ['required', 'string']])['seating_plan_id']);
        try {
            $applier->apply($event, $plan);
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Seating plan \"{$plan->name}\" copied into this event. You can now adjust it here without changing the plan.");
    }

    public function storeSeatGroup(SeatGroupRequest $request, Event $event)
    {
        $group = $event->seatGroups()->create($request->validated() + ['sort_order' => (int) $event->seatGroups()->max('sort_order') + 1]);
        $event->bumpConfigVersion();
        $this->audit->log('seat_group.created', $group, [], $request->validated(), null, $event->id);

        return back()->with('success', "Seat group {$group->name} created.".$this->capacityWarning($event));
    }

    public function updateSeatGroup(SeatGroupRequest $request, Event $event, SeatGroup $seatGroup)
    {
        $this->audit->update($seatGroup, $request->validated(), 'seat_group.updated');
        $event->bumpConfigVersion();

        return back()->with('success', "Seat group {$seatGroup->name} saved.".$this->capacityWarning($event));
    }

    /**
     * One click: a seat group for every zone of the venue that doesn't have one in this
     * event yet, using the zone's code, name and the seats still free in it.
     */
    public function seatGroupsFromZones(Event $event)
    {
        $this->authorize('configureGates', $event);
        $palette = ['#0800b5', '#d80100', '#ca8a04', '#16a34a', '#7c3aed', '#0891b2', '#ea580c', '#db2777'];
        $created = [];
        DB::transaction(function () use ($event, $palette, &$created) {
            $used = $event->seatGroups()->pluck('venue_zone_id')->filter()->flip();
            $codes = $event->seatGroups()->pluck('code')->flip();
            $order = (int) $event->seatGroups()->max('sort_order');
            foreach ($event->venue->zones()->orderBy('code')->get() as $zone) {
                $free = $zone->capacity - ZoneCapacity::eventUsage($zone->id, $event->id);
                if (isset($used[$zone->id]) || $free <= 0) {
                    continue;
                }
                $code = $zone->code;
                for ($i = 2; isset($codes[$code]); $i++) {
                    $code = $zone->code.'-'.$i;
                }
                $codes[$code] = true;
                $group = $event->seatGroups()->create([
                    'venue_zone_id' => $zone->id, 'code' => $code, 'name' => $zone->name, 'capacity' => $free,
                    'color' => $palette[count($created) % count($palette)], 'status' => 'active', 'sort_order' => ++$order,
                ]);
                $this->audit->log('seat_group.created', $group, [], $group->only(['code', 'name', 'capacity', 'venue_zone_id']), 'Created from zone', $event->id);
                $created[] = "{$group->name} (".number_format($free).')';
            }
        });
        if (! $created) {
            return back()->with('error', 'Every zone already has a seat group in this event (or no seats left).');
        }
        $event->bumpConfigVersion();

        return back()->with('success', 'Created '.count($created).' seat group(s): '.implode(', ', $created).'. Next: add gates, map them to the seat groups, and add a ticket type.');
    }

    public function grantAccess(Request $request, Event $event, GateAccessManager $manager)
    {
        $this->authorize('configureGates', $event);
        $data = $request->validate([
            'seat_group_id' => ['required', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)],
            'gate_id' => ['required', Rule::exists('event_gates', 'id')->where('event_id', $event->id)],
            'is_primary' => ['boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after:now'],
            'reason' => ['nullable', 'required_with:effective_until', 'string', 'max:500'],
        ]);
        try {
            $manager->grant(
                SeatGroup::findOrFail($data['seat_group_id']), EventGate::findOrFail($data['gate_id']), (bool) ($data['is_primary'] ?? false),
                isset($data['effective_from']) ? Carbon::parse($data['effective_from']) : null,
                isset($data['effective_until']) ? Carbon::parse($data['effective_until']) : null,
                $data['reason'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['gate_id' => $e->getMessage()]);
        }

        return back()->with('success', 'Gate access updated. Scanners will pick it up on their next sync.');
    }

    public function endAccess(Request $request, Event $event, SeatGroupGateAccess $access, GateAccessManager $manager)
    {
        $this->authorize('configureGates', $event);
        abort_unless($access->seatGroup->event_id === $event->id, 404);
        $manager->end($access, $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null);

        return back()->with('success', 'Gate access ended.');
    }

    public function storeTicketType(Request $request, Event $event)
    {
        $this->authorize('configureGates', $event);
        $type = $event->ticketTypes()->create($this->ticketTypeData($request, $event));
        $event->bumpConfigVersion();
        $this->audit->log('ticket_type.created', $type, [], $type->toArray(), null, $event->id);

        return back()->with('success', 'Ticket type created.');
    }

    public function updateTicketType(Request $request, Event $event, TicketType $ticketType)
    {
        $this->authorize('configureGates', $event);
        abort_unless($ticketType->event_id === $event->id, 404);
        $this->audit->update($ticketType, $this->ticketTypeData($request, $event, $ticketType), 'ticket_type.updated');
        $event->bumpConfigVersion();

        return back()->with('success', 'Ticket type saved.');
    }

    private function ticketTypeData(Request $request, Event $event, ?TicketType $type = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('ticket_types')->where('event_id', $event->id)->ignore($type?->id)],
            'name' => ['required', 'string', 'max:120'],
            'default_seat_group_id' => ['required', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)],
            'is_walkin' => ['boolean'],
            'reentry_allowed' => ['nullable', 'boolean'],
            'max_per_registration' => ['required', 'integer', 'min:1', 'max:500'],
        ]);
    }

    private function capacityWarning(Event $event): string
    {
        $configured = $event->configuredCapacity();
        if ($configured === (int) $event->approved_capacity || $event->capacity_override) {
            return '';
        }

        return sprintf(' Warning: seat groups total %s but the approved capacity is %s.', number_format($configured), number_format($event->approved_capacity));
    }
}
