<?php

use App\Models\Event;
use App\Models\Registration;
use App\Models\Venue;
use Carbon\Carbon;
use Tests\Support\Scenario;

it('saves Manila times entered in the admin as the correct UTC instant', function () {
    $admin = Scenario::admin();
    $venue = Venue::factory()->create();
    $this->actingAs($admin)->post('/events', [
        'venue_id' => $venue->id, 'name' => 'Boxing', 'slug' => 'boxing-test', 'status' => 'registration_open', 'approved_capacity' => 1000,
        'starts_at' => '2026-12-20T13:00:00+08:00', 'ends_at' => '2026-12-20T18:00:00+08:00',
        'registration_opens_at' => '2026-12-01T08:57:00+08:00', 'registration_closes_at' => '2026-12-20T12:00:00+08:00',
        'reentry_policy' => 'none', 'duplicate_window_seconds' => 10, 'device_lease_hours' => 12,
    ])->assertSessionHasNoErrors();

    $raw = DB::table('events')->where('slug', 'boxing-test')->first();
    expect($raw->registration_opens_at)->toBe('2026-12-01 00:57:00')
        ->and($raw->starts_at)->toBe('2026-12-20 05:00:00')
        ->and(Event::where('slug', 'boxing-test')->first()->registration_opens_at->timezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-01 08:57');
});

it('opens registration at the configured Manila time', function () {
    $s = Scenario::make(['registration_opens_at' => '2026-12-01T08:57:00+08:00', 'registration_closes_at' => null]);
    $this->travelTo(Carbon::parse('2026-12-01 08:56:00', 'Asia/Manila'));
    expect($s->event->fresh()->isRegistrationOpen())->toBeFalse();
    $this->get("/e/{$s->event->slug}")->assertInertia(fn ($p) => $p->where('open', false)->where('notice', 'not_yet'));

    $this->travelTo(Carbon::parse('2026-12-01 08:58:00', 'Asia/Manila'));
    expect($s->event->fresh()->isRegistrationOpen())->toBeTrue();
    $this->get("/e/{$s->event->slug}")->assertInertia(fn ($p) => $p->where('open', true));
});

it('explains why registration is not open', function () {
    $admin = Scenario::admin();
    $event = Event::factory()->create(['status' => 'registration_open']);

    $this->actingAs($admin)->get("/events/{$event->id}")->assertInertia(fn ($p) => $p->where('summary.registration_problems', fn ($list) => collect($list)->contains(fn ($l) => str_contains($l, 'No ticket type'))));
    $this->get("/e/{$event->slug}")->assertInertia(fn ($p) => $p->where('open', false)->where('notice', 'unavailable'));
    $this->post("/e/{$event->slug}", ['leader' => ['first_name' => 'A', 'last_name' => 'B', 'phone' => '09171112233'], 'consent' => true])->assertClientError();
    expect(Registration::count())->toBe(0);

    $ready = Scenario::make();
    $this->actingAs($admin)->get("/events/{$ready->event->id}")->assertInertia(fn ($p) => $p->where('summary.registration_problems', []));
});
