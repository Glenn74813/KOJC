<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\EventSeating;
use App\Actions\Setup\GateAccessManager;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Event -> Seating. The venue's zones and gates, as this event uses them: per zone it decides on/off,
 * seats for this event, walk-ins and which gates are on; plus emergency gate changes.
 */
class GateSetupController extends Controller
{
    public function __construct(private AuditLogger $audit, private EventSeating $seating) {}

    public function index(Event $event)
    {
        $this->authorize('view', $event);
        $this->seating->sync($event);
        $now = now();
        $stats = DB::table('tickets')->where('event_id', $event->id)
            ->selectRaw("seat_group_id, SUM(status = 'active') as active, SUM(status <> 'active') as inactive")
            ->groupBy('seat_group_id')->get()->keyBy('seat_group_id');
        $checkedIn = DB::table('ticket_admissions as a')->join('tickets as t', 't.id', '=', 'a.ticket_id')
            ->where('a.event_id', $event->id)->where('a.admit_count', '>', 0)
            ->selectRaw('t.seat_group_id, COUNT(*) as n')->groupBy('t.seat_group_id')->pluck('n', 'seat_group_id');
        $gates = $event->gates()->with(['venueGate:id,status', 'assignments' => fn ($q) => $q->where('status', 'active')->with('device:id,name', 'staff:id,name')])
            ->orderBy('sort_order')->get();
        $zones = $event->venue->zones()->get()->keyBy('id');

        return Inertia::render('events/setup', [
            'event' => $event->only(['id', 'name', 'slug', 'approved_capacity', 'config_version', 'capacity_override', 'status']),
            'venue' => $event->venue->only(['id', 'name']),
            'zones' => $event->seatGroups()->orderBy('sort_order')->get()->map(function (SeatGroup $g) use ($stats, $checkedIn, $gates, $zones) {
                $zone = $zones->get($g->venue_zone_id);

                return $g->only(['id', 'code', 'name', 'color', 'status', 'capacity', 'follows_zone', 'numbered', 'allow_walkin', 'allow_online', 'allocated_count', 'venue_zone_id']) + [
                    'zone_seats' => $zone ? EventSeating::zoneSeats($zone) : 0,
                    'zone_numbering' => $zone?->seat_numbering,
                    'issued' => (int) ($stats[$g->id]->active ?? 0),
                    'voided' => (int) ($stats[$g->id]->inactive ?? 0),
                    'checked_in' => (int) ($checkedIn[$g->id] ?? 0),
                    'remaining' => max(0, $g->capacity - $g->allocated_count),
                    'gates' => $gates->where('venue_zone_id', $g->venue_zone_id)->values()->map(fn (EventGate $gate) => [
                        'id' => $gate->id, 'code' => $gate->gate_code, 'name' => $gate->name, 'type' => $gate->gate_type, 'status' => $gate->status,
                        'venue_off' => $gate->venueGate && $gate->venueGate->status !== 'active',
                        'devices' => $gate->assignments->map(fn ($a) => trim(($a->device?->name ?? '').($a->staff ? ' · '.$a->staff->name : '')))->values(),
                    ]),
                ];
            }),
            'emergency' => SeatGroupGateAccess::with('seatGroup:id,code,name', 'gate:id,gate_code,name')
                ->whereIn('seat_group_id', $event->seatGroups()->select('id'))->whereNotNull('effective_until')->where('effective_until', '>', $now)
                ->orderBy('effective_from')->get()
                ->map(fn ($a) => ['id' => $a->id, 'zone' => $a->seatGroup->code.' – '.$a->seatGroup->name, 'gate' => $a->gate->gate_code.' – '.$a->gate->name,
                    'from' => $a->effective_from, 'until' => $a->effective_until, 'reason' => $a->reason, 'active' => ! $a->effective_from || $a->effective_from <= $now]),
            'allGates' => $gates->where('gate_type', '!=', 'exit')->values()->map(fn ($g) => ['id' => $g->id, 'label' => $g->gate_code.' – '.$g->name, 'zone_id' => $g->venue_zone_id]),
            'configuredCapacity' => $event->configuredCapacity(),
        ]);
    }

    /** Per zone for this event: on/off, seats (all of the zone's or a number), walk-ins. */
    public function updateZone(Request $request, Event $event, SeatGroup $seatGroup)
    {
        $this->authorize('configureGates', $event);
        $zone = $seatGroup->zone;
        $zoneSeats = $zone ? EventSeating::zoneSeats($zone) : $seatGroup->capacity;
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'inactive']), function (string $a, mixed $v, Closure $fail) use ($seatGroup) {
                if ($v === 'inactive' && $seatGroup->allocated_count > 0) {
                    $fail("{$seatGroup->name} already has ".number_format($seatGroup->allocated_count).' tickets, so it stays on. Stop selling by setting its seats to the tickets issued.');
                }
            }],
            'follows_zone' => ['boolean'],
            'capacity' => ['nullable', 'required_unless:follows_zone,true', 'integer', 'min:'.$seatGroup->allocated_count, 'max:'.$zoneSeats],
            'allow_walkin' => ['boolean'],
            'allow_online' => ['boolean'],
        ], [
            'capacity.min' => 'At least '.number_format($seatGroup->allocated_count).' (tickets already issued).',
            'capacity.max' => 'The zone has '.number_format($zoneSeats).' seats.',
        ]);
        $follows = (bool) ($data['follows_zone'] ?? false);
        $this->audit->update($seatGroup, [
            'status' => $data['status'],
            'follows_zone' => $follows,
            'capacity' => $follows ? max($zoneSeats, $seatGroup->allocated_count) : (int) $data['capacity'],
            'allow_walkin' => (bool) ($data['allow_walkin'] ?? false),
            'allow_online' => (bool) ($data['allow_online'] ?? false),
        ], 'seat_group.updated');
        $this->seating->sync($event);
        $event->bumpConfigVersion();

        return back()->with('success', "{$seatGroup->name} saved for this event.");
    }

    /** Gates are configured on the venue; an event can only switch its copy of a gate on or off. */
    public function toggleGate(Request $request, Event $event, EventGate $gate)
    {
        $this->authorize('configureGates', $event);
        abort_unless($gate->event_id === $event->id, 404);
        $status = $request->validate(['status' => ['required', Rule::in(['active', 'inactive'])]])['status'];
        if ($status === 'active' && $gate->venueGate && $gate->venueGate->status !== 'active') {
            return back()->with('error', "Gate {$gate->gate_code} is switched off for the whole venue (Configuration → Venues & seating → Gates).");
        }
        $this->audit->update($gate, ['status' => $status], 'gate.'.($status === 'active' ? 'enabled' : 'disabled'), $request->input('reason'));
        $this->seating->sync($event);
        $event->bumpConfigVersion();

        return back()->with('success', "Gate {$gate->gate_code} is ".($status === 'active' ? 'on' : 'off').' for this event.');
    }

    public function grantEmergency(Request $request, Event $event, GateAccessManager $manager)
    {
        $this->authorize('configureGates', $event);
        $data = $request->validate([
            'seat_group_id' => ['required', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)],
            'gate_id' => ['required', Rule::exists('event_gates', 'id')->where('event_id', $event->id)],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        try {
            $manager->grantEmergency(SeatGroup::findOrFail($data['seat_group_id']), EventGate::findOrFail($data['gate_id']),
                isset($data['effective_from']) ? Carbon::parse($data['effective_from']) : now(), Carbon::parse($data['effective_until']), $data['reason']);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['effective_until' => $e->getMessage()]);
        }

        return back()->with('success', 'Emergency gate change saved. Scanners pick it up on their next sync.');
    }

    public function endEmergency(Request $request, Event $event, SeatGroupGateAccess $access, GateAccessManager $manager)
    {
        $this->authorize('configureGates', $event);
        abort_unless($access->seatGroup->event_id === $event->id && $access->effective_until !== null, 404);
        $manager->end($access, $request->input('reason'));

        return back()->with('success', 'Emergency gate change ended.');
    }
}
