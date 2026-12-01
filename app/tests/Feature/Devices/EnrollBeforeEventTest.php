<?php

use App\Models\Event;
use App\Models\ScannerDevice;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

it('enrolls a phone on a server with no events, then assigns it once the event exists', function () {
    Scenario::keys();
    $admin = Scenario::admin();

    // Empty server: the Devices page offers enrollment without an event.
    $this->actingAs($admin)->get('/config/devices')->assertOk()
        ->assertInertia(fn ($p) => $p->where('waitingMode', true)->where('event', null));
    $this->actingAs($admin)->post('/config/devices/invitations', ['label' => 'Lane 1', 'ttl_minutes' => 30])->assertRedirect('/config/devices?event=none');
    $code = session('pairing')['code'];

    $phone = new FakePhone($this);
    $r = $phone->enroll($code)->assertCreated();
    $device = ScannerDevice::find($r->json('device_id'));
    expect(json_decode($r->json('config.payload'), true)['event'])->toBeNull()
        ->and($device->currentAssignment)->toBeNull();

    // The waiting phone can heartbeat, but has no tickets to download yet.
    $phone->call('POST', '/api/device/v1/heartbeat', [])->assertOk()->assertJson(['event_id' => null]);
    $phone->call('GET', '/api/device/v1/tickets')->assertStatus(409);

    // The event arrives (created or imported); the admin assigns the waiting phone.
    $s = Scenario::make(keys: false);
    $this->actingAs($admin)->get("/config/devices?event={$s->event->id}")
        ->assertInertia(fn ($p) => $p->has('waiting', 1)->where('waiting.0.id', $device->id));
    $this->actingAs($admin)->post("/config/devices/{$s->event->id}/assign-waiting", ['device_ids' => [$device->id], 'gate_id' => $s->g2->id])
        ->assertSessionHas('success');

    $phone->call('POST', '/api/device/v1/heartbeat', [])->assertJson(['event_id' => $s->event->id, 'gate_id' => $s->g2->id]);
    $s->ticket();
    expect($phone->call('GET', '/api/device/v1/tickets')->assertOk()->json('rows'))->toHaveCount(1)
        ->and(Event::count())->toBe(1);
});

it('refuses a gate of another event when assigning waiting phones', function () {
    $s = Scenario::make();
    $other = Scenario::make();
    $device = ScannerDevice::create(['device_uuid' => str_repeat('a', 32), 'name' => 'Spare', 'status' => 'active']);
    $this->actingAs(Scenario::admin())->post("/config/devices/{$s->event->id}/assign-waiting", ['device_ids' => [$device->id], 'gate_id' => $other->g1->id])
        ->assertSessionHasErrors('gate_id');
});
