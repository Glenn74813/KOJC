<?php

namespace App\Actions\Tickets;

use App\Exceptions\CapacityExceeded;
use App\Jobs\DeliverTicketCredential;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Bulk changes from Event -> Registrations -> Tickets: move tickets (one, a selection or a whole zone) to another
 * zone, or change the gate printed on them. A move re-signs the QR (scanners get the change on their next sync)
 * and gives a new seat in a numbered zone; people of one registration stay next to each other.
 */
class TicketTransfers
{
    public function __construct(private TicketService $tickets, private AuditLogger $audit) {}

    /** @return int tickets moved */
    public function move(Collection $ticketIds, SeatGroup $to, string $reason, bool $notify): int
    {
        $tickets = $this->ordered($ticketIds)->filter(fn (Ticket $t) => $t->status === 'active' && $t->seat_group_id !== $to->id)->values();
        $left = (int) $to->capacity - (int) $to->fresh()->allocated_count;
        if ($tickets->count() > $left) {
            throw new CapacityExceeded("{$to->name} has only ".number_format(max(0, $left)).' seats left; '.number_format($tickets->count()).' tickets were selected.');
        }
        $moved = 0;
        foreach ($tickets as $ticket) {
            $this->tickets->moveSeatGroup($ticket, $to, $reason);
            if ($notify) {
                DeliverTicketCredential::queueFor($ticket->load('attendee'));
            }
            $moved++;
        }

        return $moved;
    }

    /** Print another gate of the same zone on the tickets (any gate of the zone admits them anyway). @return int */
    public function setGate(Collection $ticketIds, EventGate $gate, string $reason, bool $notify): int
    {
        $tickets = Ticket::with('seatGroup')->whereIn('id', $ticketIds)->where('status', 'active')->get();
        $other = $tickets->first(fn (Ticket $t) => $t->seatGroup->venue_zone_id !== $gate->venue_zone_id);
        if ($other) {
            throw new InvalidArgumentException("Gate {$gate->gate_code} does not admit {$other->seatGroup->name}. Move those tickets to the gate's zone instead.");
        }
        DB::transaction(function () use ($tickets, $gate, $reason) {
            Ticket::whereIn('id', $tickets->pluck('id'))->update(['assigned_gate_id' => $gate->id, 'updated_at' => now()]);
            $this->audit->log('tickets.gate_changed', $gate, [], ['tickets' => $tickets->count(), 'gate' => $gate->gate_code], $reason, $gate->event_id);
        });
        if ($notify) {
            foreach ($tickets as $t) {
                DeliverTicketCredential::queueFor($t->load('attendee'));
            }
        }

        return $tickets->count();
    }

    /** Active tickets, grouped by registration so families get seats next to each other. */
    private function ordered(Collection $ids): Collection
    {
        return Ticket::with('attendee:id,registration_id')->whereIn('id', $ids)->where('status', 'active')->get()
            ->sortBy(fn (Ticket $t) => [$t->attendee?->registration_id ?? '', $t->seat_label ?? '', $t->id])->values();
    }
}
