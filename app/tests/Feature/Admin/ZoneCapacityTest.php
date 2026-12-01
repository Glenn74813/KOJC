<?php

use App\Models\Event;
use App\Models\Venue;
use Tests\Support\Scenario;

it('keeps the zones of a venue within its approved capacity', function () {
    $admin = Scenario::admin();
    $venue = Venue::factory()->create(['approved_capacity' => 1000]);
    $this->actingAs($admin)->post("/config/venues/{$venue->id}/zones", ['code' => 'A', 'name' => 'A', 'capacity' => 700])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post("/config/venues/{$venue->id}/zones", ['code' => 'B', 'name' => 'B', 'capacity' => 301])->assertSessionHasErrors('capacity');
    $this->actingAs($admin)->post("/config/venues/{$venue->id}/zones", ['code' => 'B', 'name' => 'B', 'capacity' => 300])->assertSessionHasNoErrors();

    // Editing a zone counts only the other zones.
    $a = $venue->zones()->where('code', 'A')->first();
    $this->actingAs($admin)->put("/config/venues/{$venue->id}/zones/{$a->id}", ['code' => 'A', 'name' => 'A', 'capacity' => 701])->assertSessionHasErrors('capacity');
    $this->actingAs($admin)->put("/config/venues/{$venue->id}/zones/{$a->id}", ['code' => 'A', 'name' => 'A', 'capacity' => 650])->assertSessionHasNoErrors();

    // The venue's approved capacity can't drop below what its zones hold.
    $this->actingAs($admin)->put("/config/venues/{$venue->id}", ['name' => $venue->name, 'approved_capacity' => 900])->assertSessionHasErrors('approved_capacity');
    $this->actingAs($admin)->put("/config/venues/{$venue->id}", ['name' => $venue->name, 'approved_capacity' => 950])->assertSessionHasNoErrors();
});

it('caps seat groups by the seats of their zone, per event', function () {
    $s = Scenario::make(); // MAIN zone: 1,300 seats, already 1,300 used by UB (300) + GA (1000)
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/seat-groups";
    $data = ['code' => 'EXTRA', 'name' => 'Extra', 'status' => 'active'];

    $this->actingAs($admin)->post($url, $data + ['capacity' => 10])->assertSessionHasErrors('venue_zone_id');
    $this->actingAs($admin)->post($url, $data + ['capacity' => 1, 'venue_zone_id' => $s->mainZone->id])->assertSessionHasErrors('capacity');
    $this->actingAs($admin)->post($url, $data + ['capacity' => 5, 'venue_zone_id' => $s->vipZone->id])->assertSessionHasNoErrors();   // VIPZ: 10 seats, 5 used
    $this->actingAs($admin)->post($url, ['code' => 'MORE', 'name' => 'More', 'status' => 'active', 'capacity' => 1, 'venue_zone_id' => $s->vipZone->id])->assertSessionHasErrors('capacity');

    // An inactive seat group does not use zone seats.
    $this->actingAs($admin)->post($url, ['code' => 'OFF', 'name' => 'Off', 'status' => 'inactive', 'capacity' => 50, 'venue_zone_id' => $s->vipZone->id])->assertSessionHasNoErrors();

    // A zone cannot shrink below what seat groups use.
    $this->actingAs($admin)->put("/config/venues/{$s->event->venue_id}/zones/{$s->mainZone->id}", ['code' => 'MAIN', 'name' => 'Main', 'capacity' => 1299])->assertSessionHasErrors('capacity');
});

it('maps only gates of the seat group\'s zone; a gate changes zone on the venue', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/access";

    // VIP (zone VIPZ) cannot use X1 (zone MAIN), even though X1 is free.
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->vip->id, 'gate_id' => $s->exit->id])->assertSessionHasErrors('gate_id');

    // Move X1 to the VIP zone on the venue: allowed (no MAIN seat group uses it), and the event follows.
    $vx = $s->exit->venueGate;
    $this->actingAs($admin)->put("/config/venues/{$s->event->venue_id}/gates/{$vx->id}", ['gate_code' => 'X1', 'name' => 'Gate X1', 'gate_type' => 'exit', 'status' => 'active', 'venue_zone_id' => $s->vipZone->id])
        ->assertSessionHasNoErrors();
    expect($s->exit->fresh()->venue_zone_id)->toBe($s->vipZone->id);
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->vip->id, 'gate_id' => $s->exit->id])->assertSessionHasNoErrors();

    // G1 is used by VIP, so it can't move to MAIN until that mapping ends.
    $v1 = $s->g1->venueGate;
    $this->actingAs($admin)->put("/config/venues/{$s->event->venue_id}/gates/{$v1->id}", ['gate_code' => 'G1', 'name' => 'Gate G1', 'gate_type' => 'entry', 'status' => 'active', 'venue_zone_id' => $s->mainZone->id])
        ->assertSessionHasErrors('venue_zone_id');
});

it('lists which seat groups use each gate, so free gates are visible', function () {
    $s = Scenario::make();
    $this->actingAs(Scenario::admin())->get("/events/{$s->event->id}/setup")
        ->assertInertia(fn ($page) => $page->where('gates', function ($gates) {
            $by = collect($gates)->keyBy('gate_code');

            return count($by['X1']['used_by']) === 0 && collect($by['G2']['used_by'])->pluck('name')->sort()->values()->all() === ['General Admission', 'Upper Box'];
        }));
});

it('shows each seat group\'s gates on the setup page', function () {
    $s = Scenario::make();
    $this->actingAs(Scenario::admin())->get("/events/{$s->event->id}/setup")
        ->assertInertia(fn ($page) => $page
            ->where('seatGroups', function ($groups) {
                $ga = collect($groups)->firstWhere('code', 'GA');

                return count($ga['access']) === 2 && collect($ga['access'])->every(fn ($a) => $a['active'] === true);
            })
            ->where('zones', fn ($zones) => collect($zones)->firstWhere('code', 'MAIN')['used'] === 1300));
});

it('creates one seat group per zone in one click', function () {
    $admin = Scenario::admin();
    $venue = Venue::factory()->create(['approved_capacity' => 75000]);
    $ga = $venue->zones()->create(['code' => 'GA', 'name' => 'General Admission', 'capacity' => 70000]);
    $vip = $venue->zones()->create(['code' => 'VIP', 'name' => 'VIP', 'capacity' => 5000]);
    $event = Event::factory()->create(['venue_id' => $venue->id]);
    // VIP already has a seat group using part of the zone: it is left alone.
    $event->seatGroups()->create(['venue_zone_id' => $vip->id, 'code' => 'VIP', 'name' => 'VIP', 'capacity' => 1000]);
    $before = $event->fresh()->config_version;

    $this->actingAs($admin)->post("/events/{$event->id}/seat-groups/from-zones")->assertSessionHas('success');

    $groups = $event->seatGroups()->get()->keyBy('code');
    expect($groups)->toHaveCount(2)
        ->and($groups['GA']->venue_zone_id)->toBe($ga->id)
        ->and($groups['GA']->name)->toBe('General Admission')
        ->and($groups['GA']->capacity)->toBe(70000)
        ->and($event->fresh()->config_version)->toBeGreaterThan($before);

    // Running it again creates nothing new.
    $this->actingAs($admin)->post("/events/{$event->id}/seat-groups/from-zones")->assertSessionHas('error');
    expect($event->seatGroups()->count())->toBe(2);

    $this->actingAs(Scenario::userWithRole('Registration Staff'))->post("/events/{$event->id}/seat-groups/from-zones")->assertForbidden();
});
