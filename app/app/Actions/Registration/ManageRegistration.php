<?php

namespace App\Actions\Registration;

use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use App\Models\Event;
use App\Models\Registration;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

class ManageRegistration
{
    public function __construct(
        private TicketService $tickets,
        private ApproveRegistration $approve,
        private AuditLogger $audit,
    ) {}

    public function reject(Registration $registration, string $reason): void
    {
        $registration->update(['status' => 'rejected', 'rejected_reason' => $reason, 'waitlist_position' => null]);
        $this->audit->log('registration.rejected', $registration, [], [], $reason);
    }

    /** Cancels the registration and all its active tickets, freeing capacity. */
    public function cancel(Registration $registration, string $reason): void
    {
        DB::transaction(function () use ($registration, $reason) {
            foreach ($registration->tickets()->where('tickets.status', 'active')->get() as $ticket) {
                $this->tickets->changeStatus($ticket, 'cancelled', $reason);
            }
            $registration->update(['status' => 'cancelled', 'waitlist_position' => null]);
        });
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
        $waiting = Registration::where('event_id', $event->id)->where('status', 'waitlisted')->orderBy('waitlist_position')->get();
        foreach ($waiting as $registration) {
            try {
                if ($this->approve->handle($registration) !== 'approved') {
                    break;
                }
            } catch (CapacityExceeded) {
                break;
            }
            $promoted++;
        }
        if ($promoted) {
            $this->audit->log('waitlist.promoted', $event, [], ['count' => $promoted], null, $event->id);
        }

        return $promoted;
    }
}
