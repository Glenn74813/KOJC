<?php

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\Registration;
use App\Models\ScannerDevice;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueGate;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

it('renders every admin page for a super admin', function () {
    $s = Scenario::make();
    $s->ticket();
    $phone = FakePhone::enrolled($this, $s);
    $admin = Scenario::admin();
    $reg = Registration::first();
    $e = $s->event->id;

    foreach (['/dashboard', '/events', '/config/settings', '/config/venues', '/config/users', '/config/roles', '/audit', '/config/sync', "/events/{$e}", "/events/{$e}/setup", "/events/{$e}/form",
        "/events/{$e}/registrations", "/events/{$e}/registrations/{$reg->id}", "/events/{$e}/imports", '/config/devices', '/config/devices?scope=all',
        '/config/seating-plans', '/config/forms',
        "/events/{$e}/live", "/events/{$e}/reports", "/events/{$e}/kiosk", "/devices/{$phone->deviceId}"] as $url) {
        $this->actingAs($admin)->get($url)->assertOk();
    }
    $this->actingAs($admin)->getJson("/events/{$e}/live/data")->assertOk()->assertJsonStructure(['inside', 'gates', 'seat_groups', 'per_minute', 'devices']);
});

it('enforces role-based access', function () {
    $s = Scenario::make();
    $scanner = Scenario::userWithRole('Gate Scanner');
    $e = $s->event->id;

    $this->actingAs($scanner)->get('/config/users')->assertForbidden();
    $this->actingAs($scanner)->get("/events/{$e}/registrations")->assertForbidden();
    $this->actingAs($scanner)->get("/events/{$e}/reports/export/attendees")->assertForbidden();
    $this->actingAs($scanner)->post("/config/venues/{$s->event->venue_id}/gates", ['gate_code' => 'X', 'name' => 'X', 'gate_type' => 'entry', 'status' => 'active'])->assertForbidden();

    $staff = Scenario::userWithRole('Registration Staff');
    $this->actingAs($staff)->get("/events/{$e}/registrations")->assertOk();
    $this->actingAs($staff)->get('/config/devices')->assertForbidden();
});

it('blocks disabled staff from logging in', function () {
    $user = User::factory()->create(['status' => 'disabled']);
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors();
    $this->assertGuest();
});

it('does not offer public staff sign-up', function () {
    $this->get('/register')->assertNotFound();
});

it('configures venue gates that every open event uses, and maps them per event', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $e = $s->event;
    $venue = $e->venue;
    $before = $e->fresh()->config_version;

    // Gates are created on the venue (zone required) and appear in the event.
    $this->actingAs($admin)->post("/config/venues/{$venue->id}/gates", ['gate_code' => 'G9', 'name' => 'North', 'gate_type' => 'entry', 'status' => 'active'])->assertSessionHasErrors('venue_zone_id');
    $this->actingAs($admin)->post("/config/venues/{$venue->id}/gates", ['gate_code' => 'G9', 'name' => 'North', 'gate_type' => 'entry', 'status' => 'active', 'venue_zone_id' => $s->vipZone->id])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post("/config/venues/{$venue->id}/gates", ['gate_code' => 'G9', 'name' => 'Dup', 'gate_type' => 'entry', 'status' => 'active', 'venue_zone_id' => $s->vipZone->id])->assertSessionHasErrors('gate_code');
    $g9 = EventGate::where('event_id', $e->id)->where('gate_code', 'G9')->firstOrFail();
    expect($g9->venue_zone_id)->toBe($s->vipZone->id)->and($e->fresh()->config_version)->toBeGreaterThan($before);

    // Renaming at the venue flows into the event.
    $vg = $g9->venueGate;
    $this->actingAs($admin)->put("/config/venues/{$venue->id}/gates/{$vg->id}", ['gate_code' => 'G9', 'name' => 'North Gate', 'gate_type' => 'entry', 'status' => 'active', 'venue_zone_id' => $s->vipZone->id])->assertSessionHasNoErrors();
    expect($g9->fresh()->name)->toBe('North Gate');

    // Temporary reassignment needs a reason.
    $this->actingAs($admin)->post("/events/{$e->id}/access", ['seat_group_id' => $s->vip->id, 'gate_id' => $g9->id, 'is_primary' => true, 'effective_until' => now()->addHour()->toIso8601String()])
        ->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post("/events/{$e->id}/access", ['seat_group_id' => $s->vip->id, 'gate_id' => $g9->id, 'is_primary' => false,
        'effective_until' => now()->addHour()->toIso8601String(), 'reason' => 'G1 overcrowded'])->assertSessionHasNoErrors();

    // Changing the permanent primary gate updates printed gate on active tickets.
    $t = $s->ticket($s->vip, $s->vipType);
    $this->actingAs($admin)->post("/events/{$e->id}/access", ['seat_group_id' => $s->vip->id, 'gate_id' => $g9->id, 'is_primary' => true])->assertSessionHasNoErrors();
    expect($t->fresh()->assigned_gate_id)->toBe($g9->id)
        ->and($s->vip->primaryGate()->id)->toBe($g9->id)
        ->and(AuditLog::where('action', 'gate_access.temporary_reassignment')->where('reason', 'G1 overcrowded')->exists())->toBeTrue();

    // The event can switch a gate off for itself; a gate off at the venue can't be switched on.
    $this->actingAs($admin)->put("/events/{$e->id}/gates/{$g9->id}/status", ['status' => 'inactive'])->assertSessionHas('success');
    expect($g9->fresh()->status)->toBe('inactive');
    $this->actingAs($admin)->put("/config/venues/{$venue->id}/gates/{$vg->id}", ['gate_code' => 'G9', 'name' => 'North Gate', 'gate_type' => 'entry', 'status' => 'inactive', 'venue_zone_id' => $s->vipZone->id]);
    $this->actingAs($admin)->put("/events/{$e->id}/gates/{$g9->id}/status", ['status' => 'active'])->assertSessionHas('error');

    // Capacity cannot be reduced below what is already allocated.
    $this->actingAs($admin)->put("/events/{$e->id}/seat-groups/{$s->vip->id}", ['code' => 'VIP', 'name' => 'VIP', 'capacity' => 0, 'status' => 'active', 'venue_zone_id' => $s->vipZone->id])
        ->assertSessionHasErrors('capacity');
});

it('creates staff with a scanner PIN that verifies the same way the scanner does', function () {
    Scenario::make();
    $admin = Scenario::admin();
    $this->actingAs($admin)->post('/config/users', [
        'name' => 'Sup', 'email' => 'sup@example.com', 'status' => 'active', 'roles' => ['Gate Supervisor'], 'password' => 'a-long-password', 'scanner_pin' => '482915',
    ])->assertSessionHasNoErrors()->assertRedirect();
    $u = User::where('email', 'sup@example.com')->first();

    expect($u->hasRole('Gate Supervisor'))->toBeTrue()
        ->and(hash_pbkdf2('sha256', '482915', $u->scanner_pin_salt, 100000, 64))->toBe($u->scanner_pin_hash);
});

it('lets a supervisor manage devices from the admin', function () {
    $s = Scenario::make();
    $sup = Scenario::userWithRole('Event Admin');
    $this->actingAs($sup)->post("/config/devices/{$s->event->id}/invitations", ['gate_id' => $s->g1->id, 'label' => 'Lane 1'])
        ->assertSessionHas('pairing');
    $code = session('pairing')['code'];
    $phone = new FakePhone($this);
    $phone->enroll($code)->assertCreated();

    $this->actingAs($sup)->put("/devices/{$phone->deviceId}/assignment", ['event_id' => $s->event->id, 'gate_id' => $s->g2->id])->assertSessionHasNoErrors();
    $this->actingAs($sup)->post("/devices/{$phone->deviceId}/force-sync")->assertRedirect();
    $this->actingAs($sup)->put("/devices/{$phone->deviceId}/status", ['status' => 'lost'])->assertSessionHasErrors('reason');
    $this->actingAs($sup)->put("/devices/{$phone->deviceId}/status", ['status' => 'lost', 'reason' => 'dropped'])->assertSessionHasNoErrors();

    expect(ScannerDevice::find($phone->deviceId)->status)->toBe('lost');
});

it('audits every export', function () {
    $s = Scenario::make();
    $s->ticket();
    $admin = Scenario::admin();
    foreach (['attendees', 'checkins', 'audit', 'exceptions'] as $type) {
        $this->actingAs($admin)->get("/events/{$s->event->id}/reports/export/{$type}")->assertOk();
    }
    expect(AuditLog::where('action', 'like', 'export.%')->count())->toBe(4);
});

it('restricts Horizon and Pulse dashboards to Super Admins', function () {
    Scenario::make();
    $this->actingAs(Scenario::userWithRole('Event Admin'))->get('/horizon')->assertForbidden();
    $this->actingAs(Scenario::userWithRole('Event Admin'))->get('/pulse')->assertForbidden();
    $this->actingAs(Scenario::admin())->get('/horizon')->assertOk();
});

it('edits and deletes venue zones, refusing to delete zones still in use', function () {
    $admin = Scenario::admin();
    $venue = Venue::factory()->create();
    $free = $venue->zones()->create(['code' => 'FL', 'name' => 'Floor', 'capacity' => 100]);
    $used = $venue->zones()->create(['code' => 'LB', 'name' => 'Lower Bowl', 'capacity' => 100]);
    $event = Event::factory()->create(['venue_id' => $venue->id]);
    VenueGate::create(['venue_id' => $venue->id, 'gate_code' => 'G1', 'name' => 'Gate 1', 'venue_zone_id' => $used->id]);

    $this->actingAs($admin)->put("/config/venues/{$venue->id}/zones/{$free->id}", ['code' => 'FLR', 'name' => 'Floor area', 'description' => 'Standing', 'capacity' => 200])->assertSessionHasNoErrors();
    expect($free->fresh()->code)->toBe('FLR')
        ->and(AuditLog::where('action', 'venue_zone.updated')->exists())->toBeTrue();

    $this->actingAs($admin)->put("/config/venues/{$venue->id}/zones/{$free->id}", ['code' => 'LB', 'name' => 'Dup', 'capacity' => 1])->assertSessionHasErrors('code');

    $this->actingAs($admin)->delete("/config/venues/{$venue->id}/zones/{$used->id}")->assertSessionHas('error');
    expect($used->fresh())->not->toBeNull();

    $this->actingAs($admin)->delete("/config/venues/{$venue->id}/zones/{$free->id}")->assertSessionHas('success');
    expect($free->fresh())->toBeNull()
        ->and(AuditLog::where('action', 'venue_zone.deleted')->exists())->toBeTrue();

    $this->actingAs(Scenario::userWithRole('Gate Scanner'))->delete("/config/venues/{$venue->id}/zones/{$used->id}")->assertForbidden();
});
