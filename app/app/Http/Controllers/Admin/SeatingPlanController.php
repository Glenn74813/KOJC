<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EventGate;
use App\Models\SeatingPlan;
use App\Models\SeatingPlanGroup;
use App\Models\SeatingPlanGroupGate;
use App\Models\SeatingPlanTicketType;
use App\Models\Venue;
use App\Models\VenueGate;
use App\Models\VenueZone;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Configuration -> Seating plans: reusable seat groups, gate mapping and ticket types
 * for a venue. An event copies a plan when it is chosen; the copy is then edited per event.
 */
class SeatingPlanController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request)
    {
        $this->guard($request);

        return Inertia::render('config/seating-plans/index', [
            'plans' => SeatingPlan::with('venue:id,name')->withCount(['groups', 'ticketTypes', 'events'])->orderBy('name')->get()
                ->map(fn ($p) => $p->only(['id', 'name', 'description', 'groups_count', 'ticket_types_count', 'events_count']) + [
                    'venue' => $p->venue->name,
                    'seats' => (int) $p->groups()->sum('capacity'),
                ]),
            'venues' => Venue::orderBy('name')->get(['id', 'name', 'approved_capacity']),
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);
        $data = $request->validate([
            'venue_id' => ['required', 'exists:venues,id'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'from_zones' => ['boolean'],
        ]);
        $plan = SeatingPlan::create(collect($data)->except('from_zones')->all());
        $this->audit->log('seating_plan.created', $plan, [], ['name' => $plan->name]);
        if (! empty($data['from_zones'])) {
            $this->createGroupsFromZones($plan);
        }

        return to_route('config.seating-plans.show', $plan)->with('success', 'Seating plan created.');
    }

    public function show(Request $request, SeatingPlan $plan)
    {
        $this->guard($request);
        $plan->load(['venue.zones' => fn ($q) => $q->orderBy('code'), 'venue.gates.zone:id,code', 'groups.zone:id,code,name', 'groups.gates.gate:id,gate_code,name,status', 'ticketTypes.defaultGroup:id,name']);

        return Inertia::render('config/seating-plans/show', [
            'plan' => $plan->only(['id', 'name', 'description']) + ['venue' => $plan->venue->only(['id', 'name', 'approved_capacity'])],
            'zones' => $plan->venue->zones->map(fn ($z) => $z->only(['id', 'code', 'name', 'capacity']) + [
                'used' => (int) $plan->groups->where('venue_zone_id', $z->id)->sum('capacity'),
            ]),
            'gates' => $plan->venue->gates->map(fn ($g) => $g->only(['id', 'gate_code', 'name', 'status', 'gate_type', 'venue_zone_id']) + ['zone' => $g->zone?->code]),
            'groups' => $plan->groups->map(fn ($g) => $g->only(['id', 'code', 'name', 'color', 'capacity', 'allow_walkin', 'venue_zone_id']) + [
                'zone' => $g->zone ? $g->zone->code.' – '.$g->zone->name : null,
                'gates' => $g->gates->map(fn ($pg) => ['id' => $pg->id, 'gate_id' => $pg->venue_gate_id, 'code' => $pg->gate?->gate_code, 'is_primary' => $pg->is_primary]),
            ]),
            'ticketTypes' => $plan->ticketTypes->map(fn ($t) => $t->only(['id', 'code', 'name', 'is_walkin', 'reentry_allowed', 'max_per_registration', 'default_group_id']) + [
                'default_group' => $t->defaultGroup?->name,
            ]),
            'events' => $plan->events()->orderByDesc('starts_at')->get(['id', 'name', 'status']),
            'gateTypes' => EventGate::TYPES,
        ]);
    }

    public function update(Request $request, SeatingPlan $plan)
    {
        $this->guard($request);
        $this->audit->update($plan, $request->validate(['name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:1000']]), 'seating_plan.updated');

        return back()->with('success', 'Seating plan saved.');
    }

    public function destroy(Request $request, SeatingPlan $plan)
    {
        $this->guard($request);
        $this->audit->log('seating_plan.deleted', $plan, ['name' => $plan->name]);
        $plan->delete(); // events keep their own copies

        return to_route('config.seating-plans.index')->with('success', 'Seating plan deleted. Events that used it keep their own seating.');
    }

    public function storeGroup(Request $request, SeatingPlan $plan)
    {
        $this->guard($request);
        $plan->groups()->create($this->groupData($request, $plan) + ['sort_order' => (int) $plan->groups()->max('sort_order') + 1]);

        return back()->with('success', 'Seat group added.');
    }

    public function updateGroup(Request $request, SeatingPlan $plan, SeatingPlanGroup $group)
    {
        $this->guard($request);
        abort_unless($group->seating_plan_id === $plan->id, 404);
        $data = $this->groupData($request, $plan, $group);
        if ($data['venue_zone_id'] !== $group->venue_zone_id) {
            $group->gates()->delete(); // gates belong to the old zone
        }
        $group->update($data);

        return back()->with('success', 'Seat group saved.');
    }

    public function destroyGroup(Request $request, SeatingPlan $plan, SeatingPlanGroup $group)
    {
        $this->guard($request);
        abort_unless($group->seating_plan_id === $plan->id, 404);
        $group->delete();

        return back()->with('success', 'Seat group removed.');
    }

    public function groupsFromZones(Request $request, SeatingPlan $plan)
    {
        $this->guard($request);
        $n = $this->createGroupsFromZones($plan);

        return back()->with($n ? 'success' : 'error', $n ? "Created {$n} seat group(s) from the venue's zones, with their gates." : 'Every zone already has a seat group in this plan.');
    }

    public function storeGate(Request $request, SeatingPlan $plan, SeatingPlanGroup $group)
    {
        $this->guard($request);
        abort_unless($group->seating_plan_id === $plan->id, 404);
        $data = $request->validate([
            'venue_gate_id' => ['required', Rule::exists('venue_gates', 'id')->where('venue_id', $plan->venue_id),
                Rule::unique('seating_plan_group_gates')->where('seating_plan_group_id', $group->id),
                function (string $attr, mixed $value, Closure $fail) use ($group) {
                    if (VenueGate::whereKey($value)->value('venue_zone_id') !== $group->venue_zone_id) {
                        $fail('That gate is in another zone. Change the gate\'s zone in Configuration → Venues first.');
                    }
                }],
            'is_primary' => ['boolean'],
        ], ['venue_gate_id.unique' => 'That gate is already mapped to this seat group.']);
        DB::transaction(function () use ($group, $data) {
            if (! empty($data['is_primary'])) {
                $group->gates()->update(['is_primary' => false]);
            }
            $group->gates()->create($data + ['is_primary' => false]);
        });

        return back()->with('success', 'Gate mapped.');
    }

    public function destroyGate(Request $request, SeatingPlan $plan, SeatingPlanGroupGate $gate)
    {
        $this->guard($request);
        abort_unless($gate->group->seating_plan_id === $plan->id, 404);
        $gate->delete();

        return back()->with('success', 'Gate removed from the seat group.');
    }

    public function storeType(Request $request, SeatingPlan $plan)
    {
        $this->guard($request);
        $plan->ticketTypes()->create($this->typeData($request, $plan));

        return back()->with('success', 'Ticket type added.');
    }

    public function updateType(Request $request, SeatingPlan $plan, SeatingPlanTicketType $type)
    {
        $this->guard($request);
        abort_unless($type->seating_plan_id === $plan->id, 404);
        $type->update($this->typeData($request, $plan, $type));

        return back()->with('success', 'Ticket type saved.');
    }

    public function destroyType(Request $request, SeatingPlan $plan, SeatingPlanTicketType $type)
    {
        $this->guard($request);
        abort_unless($type->seating_plan_id === $plan->id, 404);
        $type->delete();

        return back()->with('success', 'Ticket type removed.');
    }

    /** One group per zone without a group, holding the zone's remaining seats and all its active gates. */
    private function createGroupsFromZones(SeatingPlan $plan): int
    {
        $n = 0;
        DB::transaction(function () use ($plan, &$n) {
            $palette = ['#0800b5', '#d80100', '#ca8a04', '#16a34a', '#7c3aed', '#0891b2'];
            $codes = $plan->groups()->pluck('code')->flip();
            $order = (int) $plan->groups()->max('sort_order');
            foreach ($plan->venue->zones()->orderBy('code')->get() as $zone) {
                $used = (int) $plan->groups()->where('venue_zone_id', $zone->id)->sum('capacity');
                if ($plan->groups()->where('venue_zone_id', $zone->id)->exists() || $zone->capacity - $used <= 0) {
                    continue;
                }
                $code = $zone->code;
                for ($i = 2; isset($codes[$code]); $i++) {
                    $code = $zone->code.'-'.$i;
                }
                $codes[$code] = true;
                $group = $plan->groups()->create([
                    'venue_zone_id' => $zone->id, 'code' => $code, 'name' => $zone->name, 'capacity' => $zone->capacity - $used,
                    'color' => $palette[$n % count($palette)], 'sort_order' => ++$order,
                ]);
                foreach ($plan->venue->gates()->where('venue_zone_id', $zone->id)->where('status', 'active')->get() as $i => $gate) {
                    $group->gates()->create(['venue_gate_id' => $gate->id, 'is_primary' => $i === 0]);
                }
                $n++;
            }
        });

        return $n;
    }

    private function groupData(Request $request, SeatingPlan $plan, ?SeatingPlanGroup $group = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('seating_plan_groups')->where('seating_plan_id', $plan->id)->ignore($group?->id)],
            'name' => ['required', 'string', 'max:120'],
            'color' => ['nullable', 'string', 'max:20'],
            'allow_walkin' => ['boolean'],
            'venue_zone_id' => ['required', Rule::exists('venue_zones', 'id')->where('venue_id', $plan->venue_id)],
            'capacity' => ['required', 'integer', 'min:1', function (string $attr, mixed $value, Closure $fail) use ($request, $plan, $group) {
                $zone = VenueZone::find($request->input('venue_zone_id'));
                if (! $zone) {
                    return;
                }
                $used = (int) $plan->groups()->where('venue_zone_id', $zone->id)->when($group, fn ($q) => $q->whereKeyNot($group->id))->sum('capacity');
                if ((int) $value > $zone->capacity - $used) {
                    $fail("Zone {$zone->code} has ".number_format($zone->capacity).' seats; only '.number_format(max(0, $zone->capacity - $used)).' are left in this plan.');
                }
            }],
        ], ['venue_zone_id.required' => 'Choose the zone this seat group is in.']);
    }

    private function typeData(Request $request, SeatingPlan $plan, ?SeatingPlanTicketType $type = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('seating_plan_ticket_types')->where('seating_plan_id', $plan->id)->ignore($type?->id)],
            'name' => ['required', 'string', 'max:120'],
            'default_group_id' => ['required', Rule::exists('seating_plan_groups', 'id')->where('seating_plan_id', $plan->id)],
            'is_walkin' => ['boolean'],
            'reentry_allowed' => ['nullable', 'boolean'],
            'max_per_registration' => ['required', 'integer', 'min:1', 'max:500'],
        ], ['default_group_id.required' => 'Choose the seat group this ticket type issues into.']);
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('gates.manage'), 403);
    }
}
