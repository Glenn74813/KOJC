<?php

namespace App\Actions\Registration;

use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use App\Models\Event;
use App\Models\Registration;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageRegistration
{
    public function __construct(
        private TicketService $tickets,
        private ApproveRegistration $approve,
        private AuditLogger $audit,
    ) {}

    public function reject(Registration $registration, string $reason): void
    {
        if (! in_array($registration->status, ['pending', 'waitlisted'], true)) {
            throw ValidationException::withMessages(['reason' => "This registration is already {$registration->status}. Use Cancel to withdraw its tickets."]);
        }
        $registration->update(['status' => 'rejected', 'rejected_reason' => $reason, 'waitlist_position' => null]);
        $this->audit->log('registration.rejected', $registration, [], [], $reason);
    }

    /** Cancels the registration and all its active tickets, freeing capacity. */
    public function cancel(Registration $registration, string $reason): void
    {
        DB::transaction(function () use ($registration, $reason) {
            // cancelled first, so cancelling the leader's ticket does not hand the group ticket on to a member
            $registration->update(['status' => 'cancelled', 'waitlist_position' => null]);
            foreach ($registration->tickets()->where('tickets.status', 'active')->get() as $ticket) {
                $this->tickets->changeStatus($ticket, 'cancelled', $reason);
            }
        }, 3); // retried on a deadlock
        $this->audit->log('registration.cancelled', $registration, [], [], $reason);
    }

    /**
     * Strict first-come-first-served: promote waitlisted registrations in order
     * and stop at the first one that no longer fits.
     *
     * @return int number promoted
     */
    public function promoteWaitlist(Event $event): int
    {
        $promoted = 0;
        $full = []; // zones where someone earlier in the queue did not fit: later ones for that zone keep waiting
        $waiting = Registration::where('event_id', $event->id)->where('status', 'waitlisted')->orderBy('waitlist_position')->get();
        foreach ($waiting as $registration) {
            $zone = $registration->seat_group_id ?? 'default';
            if (isset($full[$zone])) {
                continue;
            }
            try {
                if ($this->approve->handle($registration) !== 'approved') {
                    $full[$zone] = true;

                    continue;
                }
            } catch (CapacityExceeded|\RuntimeException) {
                $full[$zone] = true;

                continue;
            }
            $promoted++;
        }
        if ($promoted) {
            $this->audit->log('waitlist.promoted', $event, [], ['count' => $promoted], null, $event->id);
        }

        return $promoted;
    }
}
