<?php

use App\Models\DeviceCredential;
use App\Models\ScannerDevice;
use App\Services\Devices\DeviceManager;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

function expireKey(FakePhone $phone): void
{
    // a key the phone has been using (real phones use it right after pairing), now past its expiry
    DeviceCredential::where('device_id', $phone->deviceId)->whereNull('revoked_at')
        ->update(['expires_at' => now()->subDay(), 'last_used_at' => now()->subDays(2)]);
}

it('renews keys by itself before they expire', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    expect($phone->call('POST', '/api/device/v1/heartbeat', [])->json('rotate_credential'))->toBeFalse();

    DeviceCredential::where('device_id', $phone->deviceId)->update(['expires_at' => now()->addDays(3)]);
    expect($phone->call('POST', '/api/device/v1/heartbeat', [])->json('rotate_credential'))->toBeTrue();
});

it('lets a phone with an expired key carry on after Renew key, as the same device', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    expireKey($phone);

    // Refused, but not as an invalid key (the phone keeps its data and waits).
    $phone->call('GET', '/api/device/v1/config')->assertStatus(401)->assertJson(['code' => 'CREDENTIAL_EXPIRED']);
    $phone->call('POST', '/api/device/v1/credential/rotate')->assertStatus(401)->assertJson(['code' => 'CREDENTIAL_EXPIRED']);

    $this->actingAs(Scenario::admin())->post("/devices/{$phone->deviceId}/rotate")->assertSessionHas('error'); // expired: cannot rotate
    $this->post("/devices/{$phone->deviceId}/renew")->assertSessionHas('success');
    $phone->call('GET', '/api/device/v1/config')->assertStatus(401); // only renewing is allowed with the old key
    $phone->token = $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk()->json('token');
    $phone->call('GET', '/api/device/v1/config')->assertOk();

    $device = ScannerDevice::find($phone->deviceId);
    expect(ScannerDevice::count())->toBe(1)
        ->and($device->renewal_allowed_until)->toBeNull()
        ->and($device->currentCredential->expires_at->isFuture())->toBeTrue();
});

it('does not let a phone renew after the renewal window', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    expireKey($phone);
    app(DeviceManager::class)->allowRenewal(ScannerDevice::find($phone->deviceId));

    $this->travel(config('ems.devices.renewal_window_days') + 1)->days();
    $phone->call('POST', '/api/device/v1/credential/rotate')->assertStatus(401)->assertJson(['code' => 'CREDENTIAL_EXPIRED']);
});

it('never renews a revoked or lost phone', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $device = ScannerDevice::find($phone->deviceId);
    app(DeviceManager::class)->setStatus($device, 'lost', 'left on a bus');

    $this->actingAs(Scenario::admin())->post("/devices/{$device->id}/renew")->assertSessionHas('error');
    $this->post("/devices/{$device->id}/rotate")->assertSessionHas('error');
    expect($device->fresh()->renewal_allowed_until)->toBeNull();
    $phone->call('POST', '/api/device/v1/credential/rotate')->assertStatus(401)->assertJson(['code' => 'CREDENTIAL_INVALID']);
});

it('shows key expiry and the Renew key state on the Devices page', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    expireKey($phone);
    $this->actingAs(Scenario::admin())->get("/config/devices?event={$s->event->id}")
        ->assertInertia(fn ($p) => $p->where('devices.0.flags', fn ($f) => collect($f)->contains('key_expired'))->has('devices.0.key_expires_at'));
});

it('lets a phone ask again when the answer with its renewed key was lost', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    expireKey($phone);
    app(DeviceManager::class)->allowRenewal(ScannerDevice::find($phone->deviceId));

    $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk(); // answer lost on bad Wi-Fi
    $phone->token = $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk()->json('token'); // still on the old key
    $phone->call('GET', '/api/device/v1/config')->assertOk();
    expect(ScannerDevice::find($phone->deviceId)->renewal_allowed_until)->toBeNull(); // closed once the new key was used
});

it('rotates a working phone\'s key without opening an expired-key renewal', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $this->actingAs(Scenario::admin())->post("/devices/{$phone->deviceId}/rotate")->assertSessionHas('success');

    $device = ScannerDevice::find($phone->deviceId);
    expect($device->rotation_requested_at)->not->toBeNull()->and($device->renewal_allowed_until)->toBeNull();
    expect($phone->call('POST', '/api/device/v1/heartbeat', [])->json('rotate_credential'))->toBeTrue();
});

it('shows a rotation as pending until the phone has taken its new key', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $phone->call('POST', '/api/device/v1/heartbeat', [])->assertOk(); // the phone is connected
    $this->actingAs(Scenario::admin())->post("/devices/{$phone->deviceId}/rotate")
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'it is online'));
    $flags = fn () => $this->get("/devices/{$phone->deviceId}")->inertiaProps('device.flags');
    expect($flags())->toContain('key_rotation_pending');

    $phone->token = $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk()->json('token');
    $phone->call('GET', '/api/device/v1/config')->assertOk();
    expect($flags())->not->toContain('key_rotation_pending');
});

it('keeps a renewal possible when the reply with the renewed key was lost', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    expireKey($phone);
    $this->actingAs(Scenario::admin())->post("/devices/{$phone->deviceId}/renew")->assertSessionHas('success');
    $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk(); // the new key never reaches the phone

    // the device still shows its expired key (the one in use), so Renew expired key stays available
    $this->get("/devices/{$phone->deviceId}")->assertInertia(fn ($p) => $p->where('device.flags', fn ($f) => collect($f)->contains('key_expired')));
});
