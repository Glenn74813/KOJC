<?php

namespace App\Actions\Registration;

use App\Actions\Setup\EventSeating;
use App\Actions\Tickets\TicketService;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\Registration;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Services\AuditLogger;
use App\Support\Codes;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Fast on-site registration at a kiosk: minimal fields, walk-in ticket signed with the on-site walk-in key. */
class RegisterWalkIn
{
    public function __construct(private TicketService $tickets, private AuditLogger $audit) {}

    public function handle(Event $event, array $person, SeatGroup $seatGroup): Ticket
    {
        $find = fn () => TicketType::where('event_id', $event->id)->where('is_walkin', true)->orderBy('created_at')->first();
        $type = $find() ?? (app(EventSeating::class)->sync($event) ? $find() : null);
        if (! $type) {
            throw new RuntimeException('The event\'s seating is not set up (Seating tab).');
        }

        return DB::transaction(function () use ($event, $person, $seatGroup, $type) {
            $registration = Registration::create([
                'event_id' => $event->id,
                'reference_code' => $this->reference(),
                'type' => 'individual',
                'channel' => 'kiosk',
                'status' => 'approved',
                'consent_at' => now(),
                'consent_version' => 'kiosk',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);
            $attendee = Attendee::create([
                'event_id' => $event->id,
                'registration_id' => $registration->id,
                'first_name' => trim($person['first_name']),
                'last_name' => trim($person['last_name']),
                'phone' => $person['phone'] ?? null,
            ]);
            $registration->update(['leader_attendee_id' => $attendee->id]);
            $ticket = $this->tickets->issue($attendee, $type, $seatGroup, walkin: true);
            $this->audit->log('walkin.registered', $ticket, [], ['seat_group' => $seatGroup->code], null, $event->id);

            return $ticket;
        });
    }

    private function reference(): string
    {
        do {
            $code = 'W'.Codes::random(7);
        } while (Registration::where('reference_code', $code)->exists());

        return $code;
    }
}
