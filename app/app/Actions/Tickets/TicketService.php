<?php

namespace App\Actions\Tickets;

use App\Jobs\DeliverTicketCredential;
use App\Models\Attendee;
use App\Models\Registration;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Models\TicketStatusChange;
use App\Models\TicketType;
use App\Services\AuditLogger;
use App\Services\Credentials\TicketSigner;
use App\Support\Codes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class TicketService
{
    public function __construct(
        private SeatGroupCapacity $capacity,
        private SeatAllocator $seats,
        private TicketSigner $signer,
        private AuditLogger $audit,
    ) {}

    /** Allocate capacity and issue a signed ticket. Throws CapacityExceeded when full. */
    public function issue(Attendee $attendee, TicketType $type, ?SeatGroup $seatGroup = null, bool $walkin = false): Ticket
    {
        $seatGroup ??= $type->defaultSeatGroup;
        if (! $seatGroup || $seatGroup->event_id !== $attendee->event_id || $type->event_id !== $attendee->event_id) {
            throw new InvalidArgumentException('Ticket type or zone does not belong to this event.');
        }
        if ($walkin && ! $seatGroup->allow_walkin) {
            throw new InvalidArgumentException('Walk-in tickets are not sold in this zone.');
        }

        return DB::transaction(function () use ($attendee, $type, $seatGroup, $walkin) {
            $this->capacity->reserve($seatGroup->id);
            [$seatId, $seatLabel] = $this->seats->allocate($seatGroup) ?? [null, null];
            $event = $attendee->event;

            $ticket = new Ticket([
                'event_id' => $attendee->event_id,
                'attendee_id' => $attendee->id,
                'ticket_type_id' => $type->id,
                'seat_group_id' => $seatGroup->id,
                'venue_seat_id' => $seatId,
                'seat_label' => $seatLabel,
                'assigned_gate_id' => $seatGroup->ticketGate($attendee->registration_id)?->id,
                'short_code' => $this->uniqueShortCode(),
                'status' => 'active',
                'credential_version' => 1,
                'is_walkin' => $walkin,
                'issued_at' => now(),
                'expires_at' => ($type->valid_until ?? $event->ends_at)->copy()->addHours(config('ems.tickets.expiry_grace_hours')),
            ]);
            $ticket->id = $ticket->newUniqueId();
            $this->signer->sign($ticket)->save();
            $this->logChange($ticket, null, 'active', 'issued');

            return $ticket;
        });
    }

    /** cancel / refund / void / revoke / transfer: frees capacity and notifies scanners via the delta feed. */
    public function changeStatus(Ticket $ticket, string $status, ?string $reason = null): Ticket
    {
        if (! in_array($status, Ticket::STATUSES, true) || $status === 'active') {
            throw new InvalidArgumentException("Invalid target status {$status}.");
        }

        return DB::transaction(function () use ($ticket, $status, $reason) {
            $ticket = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            if ($ticket->status === $status) {
                return $ticket;
            }
            $from = $ticket->status;
            // The seat is freed with the capacity; seat_label stays as history.
            $ticket->update(['status' => $status, 'revoked_at' => now(), 'revoke_reason' => $reason, 'venue_seat_id' => null]);
            if ($from === 'active') {
                $this->capacity->release($ticket->seat_group_id);
            }
            $this->logChange($ticket, $from, $status, $reason);
            $this->audit->log("ticket.{$status}", $ticket, ['status' => $from], ['status' => $status], $reason);
            if ($from === 'active') {
                $this->handOverGroupTicket($ticket);
            }

            return $ticket;
        }, 3); // retried if MySQL picks it as a deadlock victim (two staff cancelling in the same group)
    }

    /** Set after changeStatus() passed a group's ticket on: who holds it now and whether it could be sent. */
    public ?array $lastHandOver = null;

    /**
     * The leader's ticket of a group left (cancelled, revoked…) while others in the group still have tickets: the
     * next of them becomes the leader and receives the group's QR, so the group can still get in. Someone who can be
     * reached (phone or email) is preferred. The QR is sent after a short delay and only if that ticket is still
     * active then, so cancelling a group's tickets one after another does not text each of them.
     */
    private function handOverGroupTicket(Ticket $ticket): void
    {
        $registrationId = DB::table('attendees')->where('id', $ticket->attendee_id)->value('registration_id');
        // Only a group holder's ticket needs the lock (most tickets are not): fewer locks, fewer lock waits.
        $isHolder = $registrationId && DB::table('registrations')->where('id', $registrationId)->where('type', 'group')
            ->where('leader_attendee_id', $ticket->attendee_id)->exists();
        if (! $isHolder) {
            return;
        }
        // Locked: two cancellations at once must not leave the group with a cancelled holder.
        $registration = Registration::whereKey($registrationId)->lockForUpdate()->first();
        if (! $registration || $registration->type !== 'group' || $registration->status !== 'approved'
            || $registration->leader_attendee_id !== $ticket->attendee_id) {
            return;
        }
        $next = Ticket::where('status', 'active')->where('attendee_id', '!=', $ticket->attendee_id)
            ->whereHas('attendee', fn ($q) => $q->where('registration_id', $registration->id))
            ->lockForUpdate() // current rows, not this transaction's snapshot: a ticket cancelled meanwhile is not picked
            ->with('attendee')->get()
            ->sortBy(fn (Ticket $t) => [$t->attendee->phone || $t->attendee->email ? 0 : 1, $t->attendee_id])
            ->first();
        if (! $next) {
            return;
        }
        $registration->update(['leader_attendee_id' => $next->attendee_id]);
        $this->logChange($next, 'active', 'active', 'now holds the group ticket'); // phones learn the new holder
        $this->audit->log('registration.leader_changed', $registration, ['leader_attendee_id' => $ticket->attendee_id], ['leader_attendee_id' => $next->attendee_id]);
        $sent = DeliverTicketCredential::queueFor($next, delaySeconds: 120);
        $this->lastHandOver = [
            'name' => $next->attendee->fullName(),
            'sent_to' => $sent ? $sent[0]->destination_masked : null,
        ];
    }

    /** Reissue after a lost/forwarded QR: bumps credential_version so the old QR is rejected. */
    public function reissue(Ticket $ticket, ?string $reason = null): Ticket
    {
        if (! $ticket->isActive()) {
            throw new InvalidArgumentException('Only active tickets can be reissued.');
        }

        return DB::transaction(function () use ($ticket, $reason) {
            $ticket->credential_version++;
            $this->signer->sign($ticket)->save();
            $this->logChange($ticket, 'active', 'active', $reason ?? 'reissued');
            $this->audit->log('ticket.reissued', $ticket, [], ['credential_version' => $ticket->credential_version], $reason);

            return $ticket;
        });
    }

    /** Move a ticket to another seat group (capacity-checked). */
    public function moveSeatGroup(Ticket $ticket, SeatGroup $to, ?string $reason = null): Ticket
    {
        return DB::transaction(function () use ($ticket, $to, $reason) {
            $locked = Ticket::whereKey($ticket->id)->lockForUpdate()->firstOrFail(['id', 'status', 'seat_group_id']);
            if ($locked->status !== 'active') {
                throw ValidationException::withMessages(['seat_group_id' => "Only active tickets can be moved; this one is {$locked->status}."]);
            }
            $ticket->seat_group_id = $locked->seat_group_id;
            if ($ticket->seat_group_id === $to->id) {
                return $ticket;
            }
            $from = $ticket->seat_group_id;
            $this->capacity->reserve($to->id);
            $this->capacity->release($from);
            $ticket->venue_seat_id = null;
            $ticket->save();
            [$ticket->venue_seat_id, $ticket->seat_label] = $this->seats->allocate($to) ?? [null, null];
            $ticket->seat_group_id = $to->id;
            $ticket->assigned_gate_id = $to->ticketGate($ticket->attendee?->registration_id)?->id;
            $ticket->credential_version++;
            $this->signer->sign($ticket)->save();
            $this->logChange($ticket, 'active', 'active', 'zone changed');
            $this->audit->log('ticket.seat_group_changed', $ticket, ['seat_group_id' => $from], ['seat_group_id' => $to->id], $reason);

            return $ticket;
        });
    }

    private function logChange(Ticket $ticket, ?string $from, string $to, ?string $reason): void
    {
        TicketStatusChange::create([
            'event_id' => $ticket->event_id,
            'ticket_id' => $ticket->id,
            'from_status' => $from,
            'to_status' => $to,
            'credential_version' => $ticket->credential_version,
            'changed_by' => auth()->id(),
            'reason' => $reason,
            'origin' => config('ems.origin'),
            'changed_at' => now(),
        ]);
    }

    private function uniqueShortCode(): string
    {
        do {
            $code = Codes::random(10);
        } while (Ticket::where('short_code', $code)->exists());

        return $code;
    }
}
