<?php

namespace App\Actions\Registration;

use App\Models\Attendee;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationForm;
use App\Models\SeatGroup;
use App\Models\TicketType;
use App\Support\BlindIndex;
use App\Support\Codes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a registration (individual or group/delegation). The data must
 * already be validated (PublicRegistrationRequest / import validator).
 *
 * $data = [
 *   'leader'  => ['first_name', 'last_name', 'phone', 'email', 'custom' => [...]],
 *   'members' => [[...same keys...], ...],
 *   'consent' => true,
 * ]
 */
class RegisterAttendees
{
    public function __construct(private ApproveRegistration $approve) {}

    public function handle(
        Event $event,
        ?RegistrationForm $form,
        array $data,
        string $channel = 'online',
        ?string $ip = null,
        bool $autoApprove = false,
        ?string $importBatchId = null,
        ?TicketType $ticketType = null,
        ?SeatGroup $seatGroup = null,
    ): Registration {
        $leaderPhoneIdx = BlindIndex::phone($data['leader']['phone'] ?? null);
        if ($leaderPhoneIdx && $this->phoneAlreadyRegistered($event, $leaderPhoneIdx)) {
            throw ValidationException::withMessages(['leader.phone' => 'This mobile number is already registered for this event.']);
        }

        // Creating and auto-approving succeed or fail together: when approval refuses (zone full and no waitlist,
        // no zone on), no half-made "pending" registration is left behind to block the number from trying again.
        return DB::transaction(function () use ($event, $form, $data, $channel, $ip, $importBatchId, $seatGroup, $autoApprove, $ticketType) {
            $members = $data['members'] ?? [];
            $registration = Registration::create([
                'event_id' => $event->id,
                'form_id' => $form?->id,
                'seat_group_id' => $seatGroup?->id, // the zone chosen; approval and waitlist promotion use it
                'reference_code' => $this->uniqueReference(),
                'type' => $members ? 'group' : 'individual',
                'channel' => $channel,
                'status' => 'pending',
                'consent_at' => ! empty($data['consent']) ? now() : null,
                'consent_version' => ! empty($data['consent']) ? $form?->consent_version : null,
                'submitted_ip' => $ip,
                'import_batch_id' => $importBatchId,
            ]);

            $leader = $this->createAttendee($event, $registration, $data['leader']);
            foreach ($members as $member) {
                $this->createAttendee($event, $registration, $member);
            }
            $registration->update(['leader_attendee_id' => $leader->id]);

            if ($autoApprove || ! ($form?->requires_approval ?? false)) {
                $this->approve->handle($registration, $ticketType, $seatGroup);
            }

            return $registration->refresh();
        });
    }

    private function createAttendee(Event $event, Registration $registration, array $p): Attendee
    {
        return Attendee::create([
            'event_id' => $event->id,
            'registration_id' => $registration->id,
            'first_name' => trim($p['first_name']),
            'last_name' => trim($p['last_name']),
            'phone' => $p['phone'] ?? null,
            'email' => $p['email'] ?? null,
            'custom_fields' => $p['custom'] ?? null,
        ]);
    }

    public function phoneAlreadyRegistered(Event $event, string $phoneIdx): bool
    {
        return Attendee::where('event_id', $event->id)
            ->where('phone_bidx', $phoneIdx)
            ->whereHas('registration', fn ($q) => $q->whereNotIn('status', ['cancelled', 'rejected']))
            ->exists();
    }

    private function uniqueReference(): string
    {
        do {
            $code = Codes::random(8);
        } while (Registration::where('reference_code', $code)->exists());

        return $code;
    }
}
