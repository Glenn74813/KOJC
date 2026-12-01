<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Setup\FormTemplateApplier;
use App\Actions\Setup\SeatingPlanApplier;
use App\Actions\Setup\VenueGateSync;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EventRequest;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\FormTemplate;
use App\Models\SeatingPlan;
use App\Models\Venue;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class EventController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', Event::class);

        return Inertia::render('events/index', [
            'events' => Event::with('venue:id,name')->withCount(['tickets as active_tickets' => fn ($q) => $q->where('status', 'active')])
                ->orderByDesc('starts_at')->get(),
            'venues' => Venue::orderBy('name')->get(['id', 'name', 'approved_capacity']),
            'statuses' => Event::STATUSES,
            'policies' => Event::REENTRY_POLICIES,
            'plans' => SeatingPlan::orderBy('name')->get(['id', 'name', 'venue_id']),
            'templates' => FormTemplate::orderBy('name')->get(['id', 'name']),
            'defaults' => [
                'reentry_policy' => config('ems.events.default_reentry_policy'),
                'duplicate_window_seconds' => (int) config('ems.events.default_duplicate_window_seconds'),
                'device_lease_hours' => (int) config('ems.events.default_device_lease_hours'),
            ],
        ]);
    }

    public function store(EventRequest $request, AuditLogger $audit, VenueGateSync $gates,
        SeatingPlanApplier $plans, FormTemplateApplier $forms)
    {
        $data = $request->validated();
        $event = Event::create(collect($data)->except(['seating_plan_id', 'form_template_id'])->all());
        $audit->log('event.created', $event, [], $data, null, $event->id);
        // Pre-created configuration: venue gates, seating plan, registration form.
        $gates->syncEvent($event);
        if (! empty($data['seating_plan_id'])) {
            $plans->apply($event, SeatingPlan::findOrFail($data['seating_plan_id']));
        }
        if (! empty($data['form_template_id'])) {
            $forms->apply($event, FormTemplate::findOrFail($data['form_template_id']));
        }

        return to_route('events.show', $event)->with('success', 'Event created. Next: add gates and seat groups.');
    }

    public function show(Event $event)
    {
        $this->authorize('view', $event);
        $event->load('venue', 'sessions');
        $configured = $event->configuredCapacity();
        $stats = DB::table('tickets')->where('event_id', $event->id)
            ->selectRaw("SUM(status = 'active') as active, SUM(status <> 'active') as inactive")->first();

        return Inertia::render('events/show', [
            'event' => $event,
            'venues' => Venue::orderBy('name')->get(['id', 'name', 'approved_capacity']),
            'statuses' => Event::STATUSES,
            'policies' => Event::REENTRY_POLICIES,
            'summary' => [
                'configured_capacity' => $configured,
                'capacity_mismatch' => $configured !== (int) $event->approved_capacity,
                'gates' => $event->gates()->count(),
                'seat_groups' => $event->seatGroups()->count(),
                'registrations' => $event->registrations()->count(),
                'pending' => $event->registrations()->where('status', 'pending')->count(),
                'waitlisted' => $event->registrations()->where('status', 'waitlisted')->count(),
                'tickets_active' => (int) $stats->active,
                'tickets_inactive' => (int) $stats->inactive,
                'checked_in' => DB::table('ticket_admissions')->where('event_id', $event->id)->where('admit_count', '>', 0)->count(),
                'devices' => DB::table('scanner_device_assignments')->where('event_id', $event->id)->where('status', 'active')->count(),
                'public_url' => route('public.register', $event->slug),
                'registration_problems' => $event->registrationProblems(),
                'seating_plan' => $event->seatingPlan?->name,
                'form_template' => $event->formTemplate?->name,
            ],
        ]);
    }

    public function update(EventRequest $request, Event $event, AuditLogger $audit)
    {
        $audit->update($event, collect($request->validated())->except(['seating_plan_id', 'form_template_id'])->all(), 'event.updated', $request->input('capacity_override_reason'));
        $event->bumpConfigVersion();

        return back()->with('success', 'Event saved.');
    }

    public function storeSession(Request $request, Event $event)
    {
        $this->authorize('update', $event);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        $event->sessions()->create($data);

        return back()->with('success', 'Session added.');
    }

    public function destroySession(Event $event, EventSession $session)
    {
        $this->authorize('update', $event);
        abort_unless($session->event_id === $event->id, 404);
        $session->delete();

        return back()->with('success', 'Session removed.');
    }
}
