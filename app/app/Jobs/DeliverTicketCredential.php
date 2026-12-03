<?php

namespace App\Jobs;

use App\Mail\TicketMail;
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
        $attendee = $ticket->attendee;
        $delivery->increment('attempts');

        try {
            if ($delivery->channel === 'sms') {
                $url = URL::signedRoute('tickets.public', ['ticket' => $ticket->id]);
                $message = strtr((string) config('ems.sms.ticket_template'), [
                    '{name}' => $attendee->first_name, '{event}' => $ticket->event->name, '{code}' => $ticket->short_code, '{url}' => $url,
                ]);
                $id = $sms->send($attendee->phone, $message);
                $delivery->update(['status' => 'sent', 'provider' => $sms->name(), 'provider_message_id' => $id, 'sent_at' => now(), 'last_error' => null]);
            } else {
                Mail::to($attendee->email)->send(new TicketMail($ticket));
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
    public static function queueFor(Ticket $ticket, ?array $channels = null): array
    {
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
                'channel' => $channel,
                'destination_masked' => $channel === 'sms' ? PhoneNumber::mask($destination) : self::maskEmail($destination),
                'status' => 'queued',
            ]);
            self::dispatch($delivery->id)->afterCommit();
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
}
