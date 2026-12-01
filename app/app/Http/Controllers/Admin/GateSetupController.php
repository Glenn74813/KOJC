<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\GateAccessManager;
use App\Actions\Setup\ZoneCapacity;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GateRequest;
use App\Http\Requests\Admin\SeatGroupRequest;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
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

    public function index(Event $event)
    {
        $this->authorize('view', $event);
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
            'gateTypes' => EventGate::TYPES,
            'configuredCapacity' => $event->configuredCapacity(),
        ]);
    }

    public function storeGate(GateRequest $request, Event $event)
    {
        $gate = $event->gates()->create($request->validated() + ['sort_order' => (int) $event->gates()->max('sort_order') + 1]);
        $event->bumpConfigVersion();
        $this->audit->log('gate.created', $gate, [], $request->validated(), null, $event->id);

        return back()->with('success', "Gate {$gate->gate_code} created.");
    }

    public function updateGate(GateRequest $request, Event $event, EventGate $gate)
    {
        $this->audit->update($gate, $request->validated(), 'gate.updated', $request->input('reason'));
        $event->bumpConfigVersion();

        return back()->with('success', "Gate {$gate->gate_code} saved.");
    }

    public function reorderGates(Request $request, Event $event)
    {
        $this->authorize('configureGates', $event);
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['string']])['ids'];
        foreach ($ids as $i => $id) {
            EventGate::where('event_id', $event->id)->whereKey($id)->update(['sort_order' => $i + 1]);
        }
        $event->bumpConfigVersion();

        return back();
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
