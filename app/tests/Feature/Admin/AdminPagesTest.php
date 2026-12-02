<?php

use App\Models\AuditLog;
use App\Models\Registration;
use App\Models\ScannerDevice;
use App\Models\User;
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
        '/config/zones', '/config/seats', '/config/gate-assignments', '/config/gates', "/config/seats?zone={$s->vipZone->id}", '/config/forms',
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
    $this->actingAs($scanner)->post('/config/gates', ['code' => 'X', 'name' => 'X', 'gate_type' => 'entry'])->assertForbidden();
    $this->actingAs($scanner)->post('/config/gate-assignments', ['venue_id' => $s->event->venue_id, 'status' => 'active'])->assertForbidden();
    $this->actingAs($scanner)->get('/config/zones')->assertForbidden();
    $this->actingAs($scanner)->post('/config/seats', ['zone_id' => $s->vipZone->id, 'from' => 1, 'to' => 2])->assertForbidden();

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

it('creates staff with a scanner PIN that verifies the same way the scanner does', function () {
    Scenario::make();
    $admin = Scenario::admin();
    $this->actingAs($admin)->post('/config/users', [
        'name' => 'Sup', 'email' => 'sup@example.com', 'status' => 'active', 'roles' => ['Gate Supervisor'], 'password' => 'a-long-password', 'scanner_pin' => '482915',
    ])->assertSessionHasNoErrors()->assertRedirect();
    $u = User::where('email', 'sup@example.com')->first();

    expect($u->hasRole('Gate Supervisor'))->toBeTrue()
        ->and(hash_pbkdf2('sha256', '482915', $u->scanner_pin_salt, 600000, 64))->toBe($u->scanner_pin_hash)
        ->and($u->scanner_pin_iterations)->toBe(600000);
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
