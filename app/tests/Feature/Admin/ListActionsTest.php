<?php

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\ScannerDevice;
use App\Models\User;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

it('deletes only unused events', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $empty = Event::factory()->create(['venue_id' => $s->event->venue_id]);
    $s->ticket();

    $this->actingAs($admin)->delete("/events/{$s->event->id}")->assertSessionHas('error');
    expect(Event::find($s->event->id))->not->toBeNull();

    $this->actingAs($admin)->delete("/events/{$empty->id}")->assertRedirect('/events')->assertSessionHas('success');
    expect(Event::find($empty->id))->toBeNull()->and(AuditLog::where('action', 'event.deleted')->count())->toBe(1);

    $this->actingAs(Scenario::userWithRole('Registration Staff'))->delete("/events/{$s->event->id}")->assertForbidden();
});

it('edits event sessions', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $session = $s->event->sessions()->create(['name' => 'Day 1', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(3)]);

    $this->actingAs($admin)->put("/events/{$s->event->id}/sessions/{$session->id}", [
        'name' => 'Day 1 – Main', 'starts_at' => now()->addDays(2)->toIso8601String(), 'ends_at' => now()->addDays(2)->addHours(4)->toIso8601String(),
    ])->assertSessionHasNoErrors();
    expect($session->fresh()->name)->toBe('Day 1 – Main');

    $this->actingAs($admin)->put("/events/{$s->event->id}/sessions/{$session->id}", ['name' => 'X', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(2)])
        ->assertSessionHasErrors('ends_at');
});

it('deletes only users without a history, never yourself or the last Super Admin', function () {
    $admin = Scenario::admin();
    $fresh = Scenario::userWithRole('Volunteer');
    $active = Scenario::userWithRole('Event Admin');
    AuditLog::create(['user_id' => $active->id, 'action' => 'event.updated', 'origin' => 'cloud', 'created_at' => now()]);

    $this->actingAs($admin)->delete("/config/users/{$admin->id}")->assertSessionHas('error');
    $this->actingAs($admin)->delete("/config/users/{$active->id}")->assertSessionHas('error');
    expect(User::find($active->id))->not->toBeNull();

    $this->actingAs($admin)->delete("/config/users/{$fresh->id}")->assertSessionHas('success');
    expect(User::find($fresh->id))->toBeNull();

    // an Event Admin cannot delete a Super Admin
    $this->actingAs($active)->delete("/config/users/{$admin->id}")->assertForbidden();
});

it('deletes only phones without scan records', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $idle = FakePhone::enrolled($this, $s, $s->g2);
    $busy = FakePhone::enrolled($this, $s, $s->g3);
    $busy->call('POST', '/api/device/v1/checkins', ['events' => [$busy->scan([
        'event_id' => $s->event->id, 'ticket_id' => $s->ticket()->id, 'result_code' => 'VALID', 'scanned_gate_id' => $s->g3->id,
    ])]])->assertOk();

    $this->actingAs($admin)->delete("/devices/{$busy->deviceId}")->assertSessionHas('error');
    expect(ScannerDevice::find($busy->deviceId))->not->toBeNull();

    $this->actingAs($admin)->delete("/devices/{$idle->deviceId}")->assertRedirect('/config/devices');
    expect(ScannerDevice::find($idle->deviceId))->toBeNull();
    $idle->call('GET', '/api/device/v1/config')->assertStatus(401);
});
