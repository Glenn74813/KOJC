<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Registration\ApproveRegistration;
use App\Actions\Registration\ManageRegistration;
use App\Actions\Registration\RegisterAttendees;
use App\Exceptions\CapacityExceeded;
use App\Http\Controllers\Controller;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\Registration;
use App\Services\AuditLogger;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use App\Support\Selfie;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class RegistrationController extends Controller
{
    public function index(Request $request, Event $event)
    {
        abort_unless($request->user()->can('registrations.view'), 403);
        $search = trim((string) $request->query('q'));
        $status = $request->query('status');
        $zone = $request->query('zone');

        $query = Registration::where('event_id', $event->id)
            ->with(['leader:id,first_name,last_name', 'attendees:id,registration_id'])
            ->withCount('attendees')
            ->when($status, fn ($q) => $q->where('status', $status))
            // registrations with a ticket in the zone, or that chose it (pending / waitlisted)
            ->when($zone, fn ($q) => $q->where(fn ($q) => $q->where('seat_group_id', $zone)->orWhereHas('attendees.tickets', fn ($t) => $t->where('seat_group_id', $zone))))
            ->when($search !== '', function ($q) use ($search, $event) {
                $phoneIdx = PhoneNumber::isValid($search) ? BlindIndex::phone($search) : null;
                $emailIdx = str_contains($search, '@') ? BlindIndex::email($search) : null;
                $q->where(function ($q) use ($search, $phoneIdx, $emailIdx, $event) {
                    $q->where('reference_code', strtoupper($search))
                        ->orWhereHas('attendees', function ($a) use ($search, $phoneIdx, $emailIdx, $event) {
                            $a->where('event_id', $event->id)->where(function ($a) use ($search, $phoneIdx, $emailIdx) {
                                $a->where('search_name', 'like', '%'.Str::lower($search).'%');
                                if ($phoneIdx) {
                                    $a->orWhere('phone_bidx', $phoneIdx);
                                }
                                if ($emailIdx) {
                                    $a->orWhere('email_bidx', $emailIdx);
                                }
                            });
                        })
                        // a ticket code, or a seat ("GA-01234")
                        ->orWhereHas('attendees.tickets', fn ($t) => $t->where('short_code', strtoupper($search))
                            ->orWhere(fn ($s) => $s->where('seat_label', strtoupper($search))->where('status', 'active')));
                });
            })
            ->orderByRaw("FIELD(status, 'pending', 'waitlisted', 'approved', 'rejected', 'cancelled')")
            ->orderBy('waitlist_position')->orderByDesc('created_at');

        return Inertia::render('events/registrations/index', [
            'event' => $event->only(['id', 'name', 'slug']),
            'registrations' => $query->paginate(25)->withQueryString(),
            'filters' => ['q' => $search, 'status' => $status, 'zone' => $zone],
            'zones' => $event->seatGroups()->get(['id', 'code', 'name']),
            'canRegister' => $event->registrationSeatGroup() !== null,
            'counts' => Registration::where('event_id', $event->id)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(Request $request, Event $event, Registration $registration, AuditLogger $audit)
    {
        abort_unless($request->user()->can('registrations.view') && $registration->event_id === $event->id, 403);
        $showPii = $request->user()->can('attendees.view_pii');
        $registration->load(['attendees.tickets.seatGroup:id,name', 'attendees.tickets.assignedGate:id,gate_code,name', 'attendees.tickets.deliveries', 'form.fields']);
        if ($showPii) {
            $audit->log('pii.viewed', $registration, [], [], null, $event->id);
        }

        return Inertia::render('events/registrations/show', [
            'event' => $event->only(['id', 'name', 'slug']),
            'registration' => $registration->only(['id', 'reference_code', 'type', 'channel', 'status', 'waitlist_position', 'consent_at', 'consent_version', 'created_at', 'approved_at', 'rejected_reason']),
            'fields' => $registration->form?->fields ?? [],
            'attendees' => $registration->attendees->map(fn ($a) => [
                'id' => $a->id,
                'name' => $a->fullName(),
                'phone' => $showPii ? $a->phone : PhoneNumber::mask($a->phone),
                'email' => $showPii ? $a->email : ($a->email ? '•••' : null),
                'custom' => $showPii ? $a->custom_fields : null,
                'is_leader' => $a->id === $registration->leader_attendee_id,
                'selfie_url' => $showPii && $a->selfie_path ? route('events.attendees.selfie', [$event, $a]) : null,
                'tickets' => $a->tickets->map(fn ($t) => [
                    'id' => $t->id, 'short_code' => $t->short_code, 'status' => $t->status, 'credential_version' => $t->credential_version,
                    'seat_group' => $t->seatGroup?->name, 'seat_group_id' => $t->seat_group_id, 'seat' => $t->seat_label,
                    'gate' => $t->assignedGate ? $t->assignedGate->gate_code.' – '.$t->assignedGate->name : null,
                    'deliveries' => $t->deliveries->map->only(['channel', 'status', 'destination_masked', 'sent_at', 'last_error']),
                ]),
            ]),
            'seatGroups' => $event->seatGroups()->where('status', 'active')->orderBy('sort_order')->get(['id', 'name', 'numbered']),
            'canManage' => $request->user()->can('registrations.manage'),
            'canTickets' => $request->user()->can('tickets.manage'),
        ]);
    }

    /** Manual registration by staff (phone/walk-up help desk before the event). */
    public function store(Request $request, Event $event, RegisterAttendees $register)
    {
        abort_unless($request->user()->can('registrations.manage'), 403);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', function ($attr, $value, $fail) {
                if (! PhoneNumber::isValid($value)) {
                    $fail('Enter a valid PH mobile number (09XXXXXXXXX).');
                }
            }],
            'email' => ['nullable', 'email', 'max:190'],
        ]);
        if (! $event->registrationSeatGroup()) {
            return back()->with('error', 'No zone is on for this event. Switch one on in the Seating tab first.');
        }
        try {
            $registration = $register->handle($event, $event->forms()->first(), ['leader' => $data, 'consent' => true], 'admin', $request->ip(), autoApprove: true);
        } catch (ValidationException $e) {
            // RegisterAttendees reports under "leader.*"; this form's fields have no prefix.
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => [str_replace('leader.', '', $k) => $m])->all());
        } catch (CapacityExceeded|\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return to_route('events.registrations.show', [$event, $registration])->with('success', "Registration {$registration->reference_code} created ({$registration->status}).");
    }

    public function approve(Request $request, Event $event, Registration $registration, ApproveRegistration $approve)
    {
        $this->guard($request, $event, $registration);
        try {
            $status = $approve->handle($registration);
        } catch (CapacityExceeded|\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with($status === 'approved' ? 'success' : 'error', $status === 'approved' ? 'Approved and tickets issued.' : 'Zone full — registration waitlisted.');
    }

    public function reject(Request $request, Event $event, Registration $registration, ManageRegistration $manage)
    {
        $this->guard($request, $event, $registration);
        $manage->reject($registration, $request->validate(['reason' => ['required', 'string', 'max:500']])['reason']);

        return back()->with('success', 'Registration rejected.');
    }

    public function cancel(Request $request, Event $event, Registration $registration, ManageRegistration $manage)
    {
        $this->guard($request, $event, $registration);
        $manage->cancel($registration, $request->validate(['reason' => ['required', 'string', 'max:500']])['reason']);

        return back()->with('success', 'Registration and its tickets cancelled.');
    }

    public function promoteWaitlist(Request $request, Event $event, ManageRegistration $manage)
    {
        abort_unless($request->user()->can('registrations.manage'), 403);
        $n = $manage->promoteWaitlist($event);

        return back()->with('success', $n ? "{$n} waitlisted registration(s) approved." : 'No waitlisted registration fits the remaining capacity.');
    }

    private function guard(Request $request, Event $event, Registration $registration): void
    {
        abort_unless($request->user()->can('registrations.manage') && $registration->event_id === $event->id, 403);
    }

    /** The attendee's registration selfie, decrypted for staff who may see personal details. Every view is audited. */
    public function selfie(Request $request, Event $event, Attendee $attendee, AuditLogger $audit)
    {
        abort_unless($request->user()->can('attendees.view_pii') && $attendee->event_id === $event->id, 403);
        $jpeg = Selfie::read($attendee);
        abort_if($jpeg === null, 404);
        $audit->log('pii.selfie_viewed', $attendee, [], [], null, $event->id);

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
