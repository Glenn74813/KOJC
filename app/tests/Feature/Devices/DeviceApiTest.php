<?php

use App\Actions\Tickets\TicketService;
use App\Models\ScannerDevice;
use App\Services\Credentials\KeyStore;
use App\Services\Devices\DeviceManager;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

it('refuses unregistered phones', function () {
    Scenario::make();
    $this->getJson('/api/device/v1/config')->assertStatus(401)->assertJson(['code' => 'CREDENTIAL_INVALID']);
    $this->withToken('nope.nope')->getJson('/api/device/v1/tickets')->assertStatus(401);
});

it('requires a valid request signature from the enrolled key', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $phone->call('GET', '/api/device/v1/config')->assertOk();
    $phone->call('GET', '/api/device/v1/config', sign: false)->assertStatus(401)->assertJson(['code' => 'SIGNATURE_INVALID']);
    $phone->call('GET', '/api/device/v1/config', tsMs: (int) (microtime(true) * 1000) - 3600_000)
        ->assertStatus(401)->assertJson(['code' => 'SIGNATURE_STALE']);
});

it('blocks suspended and revoked devices, and re-activation restores a suspended one', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $device = ScannerDevice::find($phone->deviceId);

    app(DeviceManager::class)->setStatus($device, 'suspended', 'break');
    $phone->call('GET', '/api/device/v1/config')->assertStatus(403)->assertJson(['code' => 'DEVICE_SUSPENDED']);
    app(DeviceManager::class)->setStatus($device->fresh(), 'active');
    $phone->call('GET', '/api/device/v1/config')->assertOk();

    app(DeviceManager::class)->setStatus($device->fresh(), 'revoked', 'compromised');
    $phone->call('POST', '/api/device/v1/checkins', ['events' => []])->assertStatus(401);
});

it('signs the config bundle with the bundle key and includes only public keys', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $r = $phone->call('GET', '/api/device/v1/config')->assertOk();
    $bundleKey = app(KeyStore::class)->publicKey($r->json('kid'));

    expect(sodium_crypto_sign_verify_detached(base64_decode($r->json('signature')), $r->json('payload'), $bundleKey))->toBeTrue();
    $payload = json_decode($r->json('payload'), true);
    expect(collect($payload['keys'])->pluck('purpose')->unique()->sort()->values()->all())->toBe(['ticket', 'walkin'])
        ->and(collect($payload['access'])->where('seat_group_id', $s->ga->id)->count())->toBe(2)
        ->and($r->json('payload'))->not->toContain('PRIVATE');
});

it('downloads tickets in compact pages with minimal personal data', function () {
    $s = Scenario::make();
    foreach (range(1, 5) as $i) {
        $s->ticket(attendee: ['phone' => '0917000000'.$i, 'email' => "p{$i}@example.com"]);
    }
    $phone = FakePhone::enrolled($this, $s);
    $page1 = $phone->call('GET', '/api/device/v1/tickets?limit=3')->assertOk();
    $page2 = $phone->call('GET', '/api/device/v1/tickets?limit=3&after='.$page1->json('next_cursor'))->assertOk();

    expect(count($page1->json('rows')))->toBe(3)->and(count($page2->json('rows')))->toBe(2)
        ->and($page2->json('next_cursor'))->toBeNull()
        ->and($page1->json('rows.0.7'))->toMatch('/^09\d\d\*\*\*\d{4}$/')
        ->and(json_encode($page1->json()))->not->toContain('@example.com');
});

it('reports heartbeat health and hands out force-sync and rotation directives', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $device = ScannerDevice::find($phone->deviceId);
    app(DeviceManager::class)->requestForceSync($device);
    app(DeviceManager::class)->requestRotation($device);

    $r = $phone->call('POST', '/api/device/v1/heartbeat', ['battery_level' => 15, 'pending_queue_count' => 7, 'app_version' => '1.2.0'])->assertOk();
    expect($r->json('force_sync'))->toBeTrue()->and($r->json('rotate_credential'))->toBeTrue()
        ->and($device->fresh()->battery_level)->toBe(15)->and($device->fresh()->pending_queue_count)->toBe(7);

    $old = $phone->token;
    $phone->token = $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk()->json('token');
    $phone->call('GET', '/api/device/v1/config')->assertOk();
    $phone->token = $old;
    $phone->call('GET', '/api/device/v1/config')->assertStatus(401);
});

it('delivers cancellations and gate changes to a phone when it reconnects', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s);
    $seq = $phone->call('GET', '/api/device/v1/tickets')->json('max_seq');
    $configVersion = json_decode($phone->call('GET', '/api/device/v1/config')->json('payload'), true)['event']['config_version'];

    // While the phone is "offline": cancel a ticket and change the gate config.
    app(TicketService::class)->changeStatus($ticket, 'cancelled', 'refund');
    $s->event->bumpConfigVersion();
    app(DeviceManager::class)->assign(ScannerDevice::find($phone->deviceId), $s->event, $s->g3, null);

    $changes = $phone->call('GET', "/api/device/v1/ticket-changes?since={$seq}")->assertOk();
    expect($changes->json('rows.0.0'))->toBe($ticket->id)->and($changes->json('rows.0.4'))->toBe('cancelled');

    $hb = $phone->call('POST', '/api/device/v1/heartbeat', ['config_version' => $configVersion])->assertOk();
    expect($hb->json('config_version'))->toBeGreaterThan($configVersion)->and($hb->json('gate_id'))->toBe($s->g3->id);
});
