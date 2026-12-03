<?php

namespace App\Http\Controllers\Public;

use App\Actions\Registration\RegisterAttendees;
use App\Exceptions\CapacityExceeded;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\PublicRegistrationRequest;
use App\Jobs\DeliverTicketCredential;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\Registration;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Services\Credentials\QrImage;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use App\Support\Selfie;
use App\Support\Turnstile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;

class PublicRegistrationController extends Controller
{
    public function home()
    {
        return Inertia::render('public/home', [
            'events' => Event::whereIn('status', ['registration_open', 'registration_closed', 'live'])->orderBy('starts_at')
                ->with('venue:id,name')->get(['id', 'name', 'slug', 'starts_at', 'status', 'registration_closes_at', 'poster_path', 'venue_id'])
                ->map(fn ($e) => $e->only(['id', 'name', 'slug', 'starts_at', 'status', 'registration_closes_at']) + [
                    'open' => $e->isRegistrationOpen() && $e->registrationProblems() === [],
                    'poster_url' => $e->posterUrl(),
                    'venue' => $e->venue?->name,
                ]),
        ]);
    }

    public function show(Event $event)
    {
        $form = $event->forms()->where('status', 'active')->with('fields')->first();

        $open = $form !== null && $event->isRegistrationOpen() && $event->registrationProblems() === [];

        return Inertia::render('public/register', [
            'event' => $event->only(['name', 'slug', 'description', 'starts_at', 'ends_at', 'registration_opens_at', 'registration_closes_at']) + ['venue' => $event->venue?->name, 'poster_url' => $event->posterUrl()],
            'open' => $open,
            // Why it is not open, in attendee terms.
            'notice' => $open ? null : match (true) {
                $event->status === 'registration_open' && $event->registration_opens_at?->isFuture() => 'not_yet',
                $event->registration_closes_at?->isPast() || $event->status === 'registration_closed' => 'closed',
                default => 'unavailable',
            },
            'form' => $form?->only(['max_group_size', 'email_required', 'selfie_required', 'consent_text', 'consent_version', 'requires_approval']),
            // Seats left per zone; attendees choose among the zones open for online registration.
            'zones' => $this->zoneAvailability($event),
            'waitlist' => (bool) ($form?->waitlist_enabled ?? false),
            'fields' => $form?->fields->map->only(['key', 'label', 'type', 'options', 'is_required', 'applies_to']) ?? [],
            'turnstile_site_key' => Turnstile::siteKey(),
        ]);
    }

    /** @return array<int, array{id: string, name: string, code: string, total: int, left: int, numbered: bool, walkin: bool, online: bool}> */
    private function zoneAvailability(Event $event): array
    {
        $groups = $event->seatGroups()->where('status', 'active')->where('capacity', '>', 0)->orderBy('sort_order')->get();

        return $groups->map(fn ($g) => [
            'id' => $g->id,
            'name' => $g->name,
            'code' => $g->code,
            'total' => (int) $g->capacity,
            'left' => max(0, (int) $g->capacity - (int) $g->allocated_count),
            'numbered' => (bool) $g->numbered,
            'walkin' => (bool) $g->allow_walkin,
            'online' => (bool) $g->allow_online,
        ])->values()->all();
    }

    public function store(PublicRegistrationRequest $request, Event $event, RegisterAttendees $register)
    {
        abort_unless($event->isRegistrationOpen() && $event->registrationProblems() === [], 403, 'Registration is not open.');
        // The photo is checked and cleaned before anything is saved, so a bad photo never leaves a half registration.
        $selfie = $request->form()->selfie_required ? Selfie::prepare($request->file('selfie')) : null;
        try {
            $zone = $request->validated('seat_group_id') ? SeatGroup::find($request->validated('seat_group_id')) : null;
            $registration = $register->handle($event, $request->form(), $request->validated(), 'online', $request->ip(), seatGroup: $zone);
        } catch (CapacityExceeded $e) {
            return back()->withErrors(['leader.first_name' => $e->getMessage()]);
        }
        if ($selfie !== null && $registration->leader) {
            Selfie::store($registration->leader, $selfie);
        }

        return redirect(URL::signedRoute('public.done', ['event' => $event->slug, 'registration' => $registration->reference_code]));
    }

    public function done(Request $request, Event $event, string $registration)
    {
        $reg = Registration::where('event_id', $event->id)->where('reference_code', $registration)->firstOrFail();

        $tickets = $reg->status === 'approved'
            ? $reg->tickets()->with('attendee:id,first_name,last_name', 'assignedGate:id,gate_code,name')->where('tickets.status', 'active')->get()
            : collect();
        // A group has one ticket (the leader's); it lists everyone it admits.
        $group = $reg->type === 'group' ? $tickets : null;
        if ($group) {
            $tickets = $tickets->where('attendee_id', $reg->leader_attendee_id)->values();
        }

        return Inertia::render('public/done', [
            'event' => $event->only(['name', 'slug', 'starts_at']),
            'reference' => $reg->reference_code,
            'status' => $reg->status,
            'group' => $group?->map(fn ($t) => ['name' => $t->attendee->first_name.' '.$t->attendee->last_name, 'seat' => $t->seat_label])->values(),
            'tickets' => $reg->status === 'approved'
                ? $tickets->map(fn ($t) => [
                    'name' => $t->attendee->first_name.' '.$t->attendee->last_name,
                    'url' => URL::signedRoute('tickets.public', ['ticket' => $t->id, 'v' => $t->credential_version]),
                    'gate' => $t->assignedGate ? $t->assignedGate->gate_code.' – '.$t->assignedGate->name : null,
                    'seat' => $t->seat_label,
                    'sent_to' => $t->deliveries()->latest()->first(['channel', 'destination_masked'])?->only(['channel', 'destination_masked']),
                ])
                : [],
        ]);
    }

    public function resendForm(Event $event)
    {
        return Inertia::render('public/resend', ['event' => $event->only(['name', 'slug']), 'turnstile_site_key' => Turnstile::siteKey()]);
    }

    /** Always answers the same way so it cannot be used to discover who registered. */
    public function resend(Request $request, Event $event)
    {
        // The human check matters here too: each resend costs an SMS.
        $data = $request->validate(['contact' => ['required', 'string', 'max:190']] + Turnstile::rules(), Turnstile::messages());
        $contact = trim($data['contact']);
        $query = Attendee::where('event_id', $event->id);
        if (str_contains($contact, '@')) {
            $query->where('email_bidx', BlindIndex::email($contact));
        } elseif (PhoneNumber::isValid($contact)) {
            $query->where('phone_bidx', BlindIndex::phone($contact));
        } else {
            $query->whereRaw('1 = 0');
        }
        $channel = str_contains($contact, '@') ? 'email' : 'sms';
        $sent = [];
        foreach ($query->with('registration', 'tickets')->limit(20)->get() as $attendee) {
            $registration = $attendee->registration;
            // Someone in a group gets the group's one QR (the leader's ticket), not a ticket of their own.
            // Only for someone who still has a ticket themselves (a member taken off the group gets nothing).
            if ($attendee->tickets->where('status', 'active')->isEmpty()) {
                continue;
            }
            $tickets = $registration?->type === 'group'
                ? Ticket::where('attendee_id', $registration->leader_attendee_id)->where('status', 'active')->get()
                : $attendee->tickets->where('status', 'active');
            foreach ($tickets as $ticket) {
                if (isset($sent[$ticket->id]) || count($sent) >= 5) {
                    continue;
                }
                $sent[$ticket->id] = true;
                // sent to the contact that asked (setRelation), even when the leader's details differ
                DeliverTicketCredential::queueFor($ticket->setRelation('attendee', $attendee), [$channel], includeGroupMembers: true);
            }
        }

        return back()->with('success', 'If that contact is registered, we have re-sent the ticket(s).');
    }

    /** Signed link sent by SMS/email: shows the QR. */
    public function ticket(Request $request, Ticket $ticket)
    {
        // Links carry the QR version they were sent with (links from before this have none). A reissued ticket has a
        // new QR: an older link must not keep showing the old one.
        if ($request->has('v') && (int) $request->query('v') !== (int) $ticket->credential_version) {
            return response()->view('public.ticket-replaced', ['ticket' => $ticket->load('event')], 410)->header('X-Robots-Tag', 'noindex');
        }
        $ticket->load('attendee.registration', 'event', 'seatGroup', 'assignedGate');
        $registration = $ticket->attendee?->registration;
        // The leader's ticket of a group admits the whole group: list who it is for.
        $group = $registration?->type === 'group' && $registration->leader_attendee_id === $ticket->attendee_id
            ? $registration->tickets()->with('attendee:id,first_name,last_name')->where('tickets.status', 'active')->get()
                ->sortBy(fn ($t) => $t->attendee_id === $ticket->attendee_id ? 0 : 1)->values()
            : null;

        return response()->view('public.ticket', [
            'ticket' => $ticket,
            'group' => $group,
            'qrSvg' => QrImage::svg($ticket->qr_payload),
            // for barcode readers (HID) at the gate: the ticket code as Code 128
            'barcode' => QrImage::code128PngDataUri($ticket->short_code),
            'tz' => config('ems.display_timezone'),
        ])->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'private, max-age=86400');
    }
}
