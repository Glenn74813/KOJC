<?php

namespace App\Services\Credentials;

use App\Models\Ticket;

class TicketSigner
{
    public function __construct(private KeyStore $keys) {}

    /** Sign the ticket and store its QR payload so any server can reprint it. */
    public function sign(Ticket $ticket): Ticket
    {
        $purpose = $ticket->is_walkin ? 'walkin' : 'ticket';
        [$key] = $this->keys->signer($purpose);
        $message = QrCodec::message(
            $key->kid,
            $ticket->is_walkin ? QrCodec::FLAG_WALKIN : 0,
            $ticket->id,
            $ticket->event_id,
            $ticket->seat_group_id,
            $ticket->credential_version,
            $ticket->expires_at->getTimestamp(),
        );
        [$kid, $signature] = $this->keys->sign($purpose, $message);
        $ticket->qr_payload = QrCodec::encode($message, $signature);
        $ticket->signing_kid = $kid;

        return $ticket;
    }

    /** Server-side verification (used by tests and the admin "check a code" tool). */
    public function verify(string $payload): ?array
    {
        $decoded = QrCodec::decode($payload);
        if (! $decoded || ! $this->keys->verify($decoded['kid'], $decoded['message'], $decoded['signature'])) {
            return null;
        }

        return $decoded;
    }
}
