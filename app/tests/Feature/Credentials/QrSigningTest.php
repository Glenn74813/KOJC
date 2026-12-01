<?php

use App\Actions\Tickets\TicketService;
use App\Console\Commands\QrTestVectors;
use App\Models\SigningKey;
use App\Models\TicketStatusChange;
use App\Services\Credentials\QrCodec;
use App\Services\Credentials\TicketSigner;
use Tests\Support\Scenario;

it('signs tickets with Ed25519 and verifies them with only the public key', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();

    $decoded = app(TicketSigner::class)->verify($ticket->qr_payload);

    expect($decoded)->not->toBeNull()
        ->and($decoded['ticket_id'])->toBe($ticket->id)
        ->and($decoded['event_id'])->toBe($s->event->id)
        ->and($decoded['seat_group_id'])->toBe($s->ga->id)
        ->and($decoded['credential_version'])->toBe(1)
        ->and($decoded['flags'])->toBe(0)
        ->and(strlen($ticket->qr_payload))->toBeLessThan(170);
});

it('rejects a tampered payload', function () {
    $s = Scenario::make();
    $payload = $s->ticket()->qr_payload;
    $raw = QrCodec::b64urlDecode(substr($payload, 3));
    $raw[5] = chr(ord($raw[5]) ^ 1);

    expect(app(TicketSigner::class)->verify(QrCodec::PREFIX.QrCodec::b64urlEncode($raw)))->toBeNull()
        ->and(app(TicketSigner::class)->verify('garbage'))->toBeNull();
});

it('contains no personal data in the QR payload', function () {
    $s = Scenario::make();
    $ticket = $s->ticket(attendee: ['first_name' => 'Juana', 'phone' => '09171234567']);
    $raw = QrCodec::b64urlDecode(substr($ticket->qr_payload, 3));

    expect($raw)->not->toContain('Juana')->not->toContain('9171234567');
});

it('signs walk-in tickets with the walk-in key and flags them', function () {
    $s = Scenario::make();
    $ticket = app(TicketService::class)->issue($s->attendee(), $s->walkin, $s->ga, walkin: true);
    $decoded = app(TicketSigner::class)->verify($ticket->qr_payload);

    expect($decoded['flags'] & QrCodec::FLAG_WALKIN)->toBe(1)
        ->and(SigningKey::where('kid', $decoded['kid'])->value('purpose'))->toBe('walkin');
});

it('refuses walk-in tickets for seat groups that do not allow walk-ins', function () {
    $s = Scenario::make();
    app(TicketService::class)->issue($s->attendee(), $s->walkin, $s->vip, walkin: true);
})->throws(InvalidArgumentException::class);

it('reissuing bumps the credential version so the old QR is superseded', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $old = $ticket->qr_payload;
    app(TicketService::class)->reissue($ticket);

    expect($ticket->fresh()->credential_version)->toBe(2)
        ->and($ticket->fresh()->qr_payload)->not->toBe($old)
        ->and(TicketStatusChange::where('ticket_id', $ticket->id)->count())->toBe(2);
});

it('keeps the shared PHP/TypeScript QR test vectors in sync', function () {
    $path = base_path('../scanner/src/core/__fixtures__/qr-vectors.json');
    expect(file_exists($path))->toBeTrue('Run php artisan ems:qr:vectors');
    expect(json_decode(file_get_contents($path), true))->toBe(QrTestVectors::vectors());
});
