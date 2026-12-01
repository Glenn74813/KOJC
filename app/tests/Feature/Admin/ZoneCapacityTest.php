<?php

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\SeatGroupGateAccess;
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

it('maps free gates from any zone (moving them) but refuses gates used by another zone', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/access";

    // G3 (zone MAIN) is used by GA -> cannot be given to VIP (zone VIPZ).
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->vip->id, 'gate_id' => $s->g3->id])->assertSessionHasErrors('gate_id');
    expect(SeatGroupGateAccess::where('seat_group_id', $s->vip->id)->where('gate_id', $s->g3->id)->exists())->toBeFalse();

    // X1 (zone MAIN) is free -> mapping it to VIP moves it into zone VIPZ, audited.
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->vip->id, 'gate_id' => $s->exit->id])->assertSessionHasNoErrors();
    expect($s->exit->fresh()->venue_zone_id)->toBe($s->vipZone->id)
        ->and(AuditLog::where('action', 'gate.zone_moved')->where('subject_id', $s->exit->id)->exists())->toBeTrue();

    // Now X1 belongs to VIP, so GA (zone MAIN) cannot take it.
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->ga->id, 'gate_id' => $s->exit->id])->assertSessionHasErrors('gate_id');

    // After removing a gate from its seat group it is free again and can move.
    $access = SeatGroupGateAccess::where('gate_id', $s->g2->id)->where('seat_group_id', $s->ga->id)->first();
    $this->actingAs($admin)->delete("/events/{$s->event->id}/access/{$access->id}");
    $access = SeatGroupGateAccess::where('gate_id', $s->g2->id)->where('seat_group_id', $s->ub->id)->first();
    $this->actingAs($admin)->delete("/events/{$s->event->id}/access/{$access->id}");
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->vip->id, 'gate_id' => $s->g2->id])->assertSessionHasNoErrors();
    expect($s->g2->fresh()->venue_zone_id)->toBe($s->vipZone->id);

    // Changing a gate's zone directly is still blocked while another zone's seat group uses it.
    $this->actingAs($admin)->put("/events/{$s->event->id}/gates/{$s->g1->id}", ['gate_code' => 'G1', 'name' => 'G1', 'gate_type' => 'entry', 'status' => 'active', 'venue_zone_id' => $s->mainZone->id])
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
