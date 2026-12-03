<?php

namespace App\Jobs;

use App\Mail\TicketMail;
use App\Models\Attendee;
use App\Models\CredentialDelivery;
use App\Models\Ticket;
use App\Services\Messaging\SmsGateway;
use App\Support\PhoneNumber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

class DeliverTicketCredential implements ShouldQueue, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public string $deliveryId) {}

    public function handle(SmsGateway $sms): void
    {
        $delivery = CredentialDelivery::with('ticket.attendee', 'ticket.event')->findOrFail($this->deliveryId);
        if ($delivery->status === 'sent') {
            return;
        }
        $ticket = $delivery->ticket;
        // Sent later than queued (a group ticket handed on): it may no longer apply, e.g. that ticket was cancelled too.
        if ($ticket->status !== 'active') {
            $delivery->update(['status' => 'skipped', 'last_error' => "Not sent: the ticket is {$ticket->status}."]);

            return;
        }
        // The person it is for: usually the ticket's holder, or the group member who asked for the group's QR.
        $attendee = $delivery->recipient_attendee_id ? (Attendee::find($delivery->recipient_attendee_id) ?? $ticket->attendee) : $ticket->attendee;
        $delivery->increment('attempts');

        try {
            if ($delivery->channel === 'sms') {
                $url = URL::signedRoute('tickets.public', ['ticket' => $ticket->id, 'v' => $ticket->credential_version]);
                $message = strtr((string) config('ems.sms.ticket_template'), [
                    '{name}' => $attendee->first_name, '{event}' => $ticket->event->name, '{code}' => $ticket->short_code, '{url}' => $url,
                ]);
                $id = $sms->send($attendee->phone, $message);
                $delivery->update(['status' => 'sent', 'provider' => $sms->name(), 'provider_message_id' => $id, 'sent_at' => now(), 'last_error' => null]);
            } else {
                Mail::to($attendee->email)->send(new TicketMail($ticket, $attendee->first_name));
                $delivery->update(['status' => 'sent', 'provider' => config('mail.default'), 'sent_at' => now(), 'last_error' => null]);
            }
        } catch (Throwable $e) {
            $delivery->update(['status' => $this->attempts() >= $this->tries ? 'failed' : 'queued', 'last_error' => substr($e->getMessage(), 0, 1000)]);
            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        CredentialDelivery::whereKey($this->deliveryId)->update(['status' => 'failed', 'last_error' => substr($e->getMessage(), 0, 1000)]);
    }

    /**
     * Queue delivery for a ticket. Without explicit channels, email is used (more reliable,
     * carries the QR image) and SMS only when the attendee gave no email address.
     */
    /**
     * Queues the ticket for delivery. A group gets one QR, the leader's: a member's own ticket is not sent unless
     * staff ask for exactly that ($includeGroupMembers).
     */
    public static function queueFor(Ticket $ticket, ?array $channels = null, bool $includeGroupMembers = false, int $delaySeconds = 0): array
    {
        if (! $includeGroupMembers && self::isGroupMember($ticket)) {
            return [];
        }
        $attendee = $ticket->attendee;
        $channels ??= [self::defaultChannel($ticket)];
        $created = [];
        foreach ($channels as $channel) {
            $destination = $channel === 'sms' ? $attendee->phone : $attendee->email;
            if (! $destination) {
                continue;
            }
            $delivery = CredentialDelivery::create([
                'ticket_id' => $ticket->id,
                // the attendee given with the ticket, when that is not the ticket's own holder
                'recipient_attendee_id' => $attendee->id !== $ticket->attendee_id ? $attendee->id : null,
                'channel' => $channel,
                'destination_masked' => $channel === 'sms' ? PhoneNumber::mask($destination) : self::maskEmail($destination),
                'status' => 'queued',
            ]);
            self::dispatch($delivery->id)->afterCommit()->delay($delaySeconds ? now()->addSeconds($delaySeconds) : null);
            $created[] = $delivery;
        }

        return $created;
    }

    /** The channel automatic delivery uses for this ticket: email, else SMS. */
    public static function defaultChannel(Ticket $ticket): string
    {
        return $ticket->attendee?->email ? 'email' : 'sms';
    }

    public static function maskEmail(string $email): string
    {
        [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return substr($user, 0, 2).'***@'.$domain;
    }

    /** The ticket belongs to someone in a group other than the leader (who holds the group's QR). */
    public static function isGroupMember(Ticket $ticket): bool
    {
        $r = DB::table('attendees as a')->join('registrations as r', 'r.id', '=', 'a.registration_id')
            ->where('a.id', $ticket->attendee_id)->first(['r.type', 'r.leader_attendee_id']);

        return $r !== null && $r->type === 'group' && $r->leader_attendee_id !== $ticket->attendee_id;
    }
}
