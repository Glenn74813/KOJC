<?php

use App\Actions\Tickets\TicketService;
use App\Services\Sync\SyncBundle;
use Illuminate\Support\Facades\URL;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

// VAPT 2026-12-03 (docs/security-review-2026-12-03.md)

it('refuses a phone or contact sent as a list with a validation error, not a crash (N1)', function () {
    $s = Scenario::make();
    $this->postJson("/e/{$s->event->slug}", ['leader' => ['first_name' => 'A', 'last_name' => 'B', 'phone' => ['x' => 1]], 'consent' => true])
        ->assertStatus(422)->assertJsonValidationErrors('leader.phone');
    $this->postJson("/e/{$s->event->slug}/resend", ['contact' => ['a']])->assertStatus(422)->assertJsonValidationErrors('contact');
});

it('keeps Horizon closed to visitors outside local development (N3)', function () {
    $this->get('/horizon')->assertForbidden();
    $this->actingAs(Scenario::userWithRole('Event Admin'))->get('/horizon')->assertForbidden();
});

it('does not advertise the PHP version (N6)', function () {
    $this->get('/login')->assertHeaderMissing('X-Powered-By');
});

it('stops an older ticket link from showing the QR after the ticket was reissued (L4)', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $old = URL::signedRoute('tickets.public', ['ticket' => $ticket->id, 'v' => $ticket->credential_version]);
    $this->get($old)->assertOk();

    app(TicketService::class)->reissue($ticket, 'forwarded');
    $this->get($old)->assertStatus(410)->assertSee('no longer valid')->assertDontSee('<svg', false);
    $this->get(URL::signedRoute('tickets.public', ['ticket' => $ticket->id, 'v' => $ticket->fresh()->credential_version]))->assertOk();
});

it('accepts a signed sync import only once (L5)', function () {
    $s = Scenario::make();
    $path = "/api/sync/v1/events/{$s->event->id}/import";
    $ts = (string) time();
    $headers = ['X-Sync-Timestamp' => $ts, 'X-Sync-Signature' => SyncBundle::signHash('POST', $path, $ts, hash('sha256', 'not a bundle'))];

    $first = $this->call('POST', $path, [], [], [], $this->transformHeadersToServerVars($headers), 'not a bundle');
    expect($first->status())->not->toBe(401); // signature accepted (the body itself is not a valid bundle)
    $this->call('POST', $path, [], [], [], $this->transformHeadersToServerVars($headers), 'not a bundle')
        ->assertStatus(401)->assertJson(['code' => 'SYNC_REPLAYED']);
});

it('limits the device API per credential, not per a header the phone chooses (L3)', function () {
    config(['ems.limits.device_api_per_key' => 2, 'ems.limits.device_api_per_ip' => 100000]);
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    foreach (['a', 'b'] as $id) {
        $this->withHeaders(['X-Device-Id' => $id]);
        $phone->call('GET', '/api/device/v1/config')->assertOk();
    }
    $this->withHeaders(['X-Device-Id' => 'c']); // a new "device id" header does not reset the limit
    $phone->call('GET', '/api/device/v1/config')->assertStatus(429);
});
