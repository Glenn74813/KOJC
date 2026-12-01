<?php

use App\Models\Event;
use App\Models\Registration;
use App\Models\ScannerDevice;
use App\Services\Devices\DeviceManager;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

it('gives a newly created registration form its default status and consent version', function () {
    $s = Scenario::make();
    $event = Event::factory()->create(['venue_id' => $s->event->venue_id]);
    $this->actingAs(Scenario::admin())->get("/events/{$event->id}/form")
        ->assertInertia(fn ($p) => $p->where('form.status', 'active')->where('form.consent_version', '1')->where('form.waitlist_enabled', true));
});

it('explains instead of crashing when manual registration or approval has no zone', function () {
    $admin = Scenario::admin();
    $event = Event::factory()->create();
    $this->actingAs($admin)->post("/events/{$event->id}/registrations", ['first_name' => 'A', 'last_name' => 'B', 'phone' => '09171234567'])
        ->assertRedirect()->assertSessionHas('error', fn ($m) => str_contains($m, 'No zone is on'));
    expect(Registration::count())->toBe(0); // nothing half-created

    $registration = Registration::create(['event_id' => $event->id, 'reference_code' => 'ABCD1234', 'status' => 'pending']);
    $this->actingAs($admin)->post("/events/{$event->id}/registrations/{$registration->id}/approve")
        ->assertRedirect()->assertSessionHas('error');
    $this->actingAs($admin)->get("/events/{$event->id}/registrations")->assertInertia(fn ($p) => $p->where('canRegister', false));
});

it('shows a duplicate mobile number error on the manual registration form field', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $s->ticket(attendee: ['phone' => '09170001111']);
    $this->actingAs($admin)->post("/events/{$s->event->id}/registrations", ['first_name' => 'A', 'last_name' => 'B', 'phone' => '0917 000 1111'])
        ->assertSessionHasErrors('phone');
});

it('only offers roles the current user may assign', function () {
    $admin = Scenario::userWithRole('Event Admin');
    $admin->givePermissionTo('users.manage');
    $this->actingAs($admin)->get('/config/users')->assertInertia(fn ($p) => $p->where('roles', fn ($r) => ! collect($r)->contains('Super Admin')));
    $this->actingAs(Scenario::admin())->get('/config/users')->assertInertia(fn ($p) => $p->where('roles', fn ($r) => collect($r)->contains('Super Admin')));
});

it('lets a device be assigned to another event\'s gates and keeps its operator', function () {
    $s = Scenario::make();
    $other = Scenario::make();
    $operator = Scenario::userWithRole('Gate Scanner');
    $phone = FakePhone::enrolled($this, $s);
    app(DeviceManager::class)->assign(ScannerDevice::find($phone->deviceId), $s->event, $s->g1, $operator->id);

    $this->actingAs(Scenario::admin())->get("/devices/{$phone->deviceId}")
        ->assertInertia(fn ($p) => $p->where('device.staff_id', $operator->id)
            ->where('gates', fn ($g) => collect($g)->pluck('event_id')->unique()->count() === 2));
});

it('tells the kiosk which zones sell walk-ins, and still sells after the hidden walk-in type is gone', function () {
    $s = Scenario::make();
    $staff = Scenario::userWithRole('Registration Staff');
    $this->actingAs($staff)->get("/events/{$s->event->id}/kiosk")->assertInertia(fn ($p) => $p->has('seatGroups', 1)->where('seatGroups.0.id', $s->ga->id));
    $s->walkin->delete(); // EventSeating recreates it on demand
    $this->actingAs($staff)->post("/events/{$s->event->id}/kiosk", ['first_name' => 'Walk', 'last_name' => 'In', 'seat_group_id' => $s->ga->id, 'print' => 'none'])
        ->assertSessionHas('walkin');
});
