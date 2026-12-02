<?php

use App\Models\AuditLog;
use App\Models\DeviceEnrollmentToken;
use App\Models\ScannerDevice;
use App\Services\Devices\DeviceManager;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

it('enrolls a phone with a single-use pairing code and binds it to the event and gate', function () {
    $s = Scenario::make();
    [$token, $code] = app(DeviceManager::class)->createInvitation($s->event, $s->g2, null);
    $phone = new FakePhone($this);

    $r = $phone->enroll($code)->assertCreated();
    $device = ScannerDevice::find($r->json('device_id'));
    $config = json_decode($r->json('config.payload'), true);

    expect($device->status)->toBe('active')
        ->and($device->currentAssignment->gate_id)->toBe($s->g2->id)
        ->and($config['device']['gate_id'])->toBe($s->g2->id)
        ->and($config['event']['id'])->toBe($s->event->id)
        ->and(sodium_crypto_sign_verify_detached(base64_decode($r->json('config.signature')), $r->json('config.payload'), base64_decode($r->json('bundle_public_key'))))->toBeTrue()
        ->and($token->fresh()->used_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'device.enrolled')->count())->toBe(1);
});

it('never stores the plaintext pairing secret', function () {
    $s = Scenario::make();
    [$token, $code] = app(DeviceManager::class)->createInvitation($s->event, $s->g1, null);
    $secret = substr(str_replace('-', '', $code), 4);

    expect(DeviceEnrollmentToken::where('token_hash', $secret)->exists())->toBeFalse()
        ->and($token->fresh()->token_hash)->toBe(hash('sha256', $secret));
});

it('cannot reuse a pairing code', function () {
    $s = Scenario::make();
    [, $code] = app(DeviceManager::class)->createInvitation($s->event, $s->g1, null);
    (new FakePhone($this))->enroll($code)->assertCreated();
    (new FakePhone($this))->enroll($code)->assertStatus(422)->assertJson(['code' => 'ENROLLMENT_FAILED']);
    expect(AuditLog::where('action', 'device.enroll_failed')->count())->toBe(1);
});

it('rejects expired pairing codes', function () {
    $s = Scenario::make();
    [, $code] = app(DeviceManager::class)->createInvitation($s->event, $s->g1, null, ttlMinutes: 5);
    $this->travel(6)->minutes();
    (new FakePhone($this))->enroll($code)->assertStatus(422);
});

it('locks a pairing code after repeated wrong guesses', function () {
    $s = Scenario::make();
    [$token, $code] = app(DeviceManager::class)->createInvitation($s->event, $s->g1, null);
    $lookup = substr(str_replace('-', '', $code), 0, 4);
    foreach (range(1, 5) as $i) {
        (new FakePhone($this))->enroll($lookup.'00000000')->assertStatus(422);
    }
    expect($token->fresh()->revoked_at)->not->toBeNull();
    (new FakePhone($this))->enroll($code)->assertStatus(422); // even the right code no longer works
});

it('rate-limits enrollment attempts', function () {
    $s = Scenario::make();
    foreach (range(1, 10) as $i) {
        (new FakePhone($this))->enroll('ZZZZ-ZZZZ-ZZZZ')->assertStatus(422);
    }
    (new FakePhone($this))->enroll('ZZZZ-ZZZZ-ZZZZ')->assertStatus(429);
});

it('lets a revoked phone re-enroll only with a new invitation, invalidating old credentials', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $oldToken = $phone->token;
    app(DeviceManager::class)->setStatus(ScannerDevice::find($phone->deviceId), 'lost', 'dropped in stands');
    $phone->call('GET', '/api/device/v1/config')->assertStatus(401);

    [, $code] = app(DeviceManager::class)->createInvitation($s->event, $s->g3, null);
    $phone->enroll($code)->assertCreated();
    expect($phone->token)->not->toBe($oldToken);
    $phone->call('GET', '/api/device/v1/config')->assertOk();
});

it('refuses to enroll a phone without a valid P-256 signing key, and rejects keyless devices', function () {
    $s = Scenario::make();
    [, $code] = app(DeviceManager::class)->createInvitation($s->event, $s->g2, null);
    $base = ['code' => $code, 'device_uuid' => 'uuid-without-key-0001'];

    $this->postJson('/api/device/v1/enroll', $base)->assertStatus(422)->assertJsonValidationErrors('public_key');
    $rsa = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]))['key'];
    $rsaSpki = preg_replace('/-----[^-]+-----|\s/', '', $rsa);
    $this->postJson('/api/device/v1/enroll', $base + ['public_key' => $rsaSpki])->assertStatus(422)->assertJsonValidationErrors('public_key');
    $this->postJson('/api/device/v1/enroll', $base + ['public_key' => 'not-a-key'])->assertStatus(422);

    // A device enrolled before keys were required must re-enroll.
    $phone = FakePhone::enrolled($this, $s, $s->g2);
    ScannerDevice::find($phone->deviceId)->forceFill(['public_key' => null])->save();
    $phone->call('GET', '/api/device/v1/config')->assertStatus(401)->assertJson(['code' => 'CREDENTIAL_INVALID']);
});
