<?php

namespace App\Actions\Registration;

use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use App\Jobs\DeliverTicketCredential;
use App\Models\Registration;
use App\Models\SeatGroup;
use App\Models\TicketType;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Approves a registration and issues one ticket per attendee. Groups are
 * all-or-nothing: if the seat group cannot fit everyone, nothing is issued
 * and the registration is waitlisted (or left pending if no waitlist).
 */
class ApproveRegistration
{
    public function __construct(private TicketService $tickets, private AuditLogger $audit) {}

    /** @return string resulting status: approved | waitlisted */
    public function handle(Registration $registration, ?TicketType $type = null, ?SeatGroup $seatGroup = null): string
    {
        if (! in_array($registration->status, ['pending', 'waitlisted'], true)) {
            return $registration->status;
        }
        $registration->loadMissing('seatGroup', 'attendees', 'event');
        $type ??= $registration->event->registrationTicketType();
        // The zone the attendee chose (kept on the registration), else the default zone.
        $chosen = $registration->seatGroup;
        $seatGroup ??= ($chosen?->status === 'active' ? $chosen : null) ?? $registration->event->registrationSeatGroup();
        if (! $type || ! $seatGroup) {
            throw new RuntimeException('No zone is on for this event (Seating tab).');
        }

        try {
            $issued = DB::transaction(function () use ($registration, $type, $seatGroup) {
                // Another request (double click, second admin, waitlist promotion) may have approved it meanwhile.
                $current = Registration::whereKey($registration->id)->lockForUpdate()->value('status');
                if (! in_array($current, ['pending', 'waitlisted'], true)) {
                    return null;
                }
                $issued = [];
                foreach ($registration->attendees as $attendee) {
                    if ($attendee->tickets()->where('status', 'active')->exists()) {
                        continue;
                    }
                    $issued[] = $this->tickets->issue($attendee, $type, $seatGroup);
                }
                $registration->update([
                    'status' => 'approved',
                    'waitlist_position' => null,
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                ]);

                return $issued;
            });
            if ($issued === null) {
                return $registration->refresh()->status;
            }
        } catch (CapacityExceeded) {
            if ($registration->form?->waitlist_enabled ?? true) {
                if ($registration->status !== 'waitlisted') {
                    $position = (int) Registration::where('event_id', $registration->event_id)->max('waitlist_position') + 1;
                    $registration->update(['status' => 'waitlisted', 'waitlist_position' => $position]);
                    $this->audit->log('registration.waitlisted', $registration);
                }

                return 'waitlisted';
            }
            throw new CapacityExceeded('Sorry, this event is fully booked.');
        }

        $this->audit->log('registration.approved', $registration, [], ['tickets' => count($issued)]);
        // A group gets one ticket: the leader's QR admits everyone (the scanner lists the group for an ID check).
        // Every member still has a ticket of their own inside the system (seat, capacity, who is inside).
        foreach ($issued as $ticket) {
            if ($registration->type === 'group' && $ticket->attendee_id !== $registration->leader_attendee_id) {
                continue;
            }
            DeliverTicketCredential::queueFor($ticket->setRelation('attendee', $registration->attendees->firstWhere('id', $ticket->attendee_id)));
        }

        return 'approved';
    }
}
