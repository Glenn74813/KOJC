<?php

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

it('only lets a seat group use gates of its own zone', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/access";

    // VIP (zone VIPZ) -> G3 (zone MAIN) is refused.
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->vip->id, 'gate_id' => $s->g3->id])->assertSessionHasErrors('gate_id');
    expect(SeatGroupGateAccess::where('seat_group_id', $s->vip->id)->where('gate_id', $s->g3->id)->exists())->toBeFalse();

    // GA -> X1 (both MAIN) is fine.
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->ga->id, 'gate_id' => $s->exit->id])->assertSessionHasNoErrors();

    // Moving a mapped gate or seat group into another zone is blocked until the mappings end.
    $this->actingAs($admin)->put("/events/{$s->event->id}/gates/{$s->g1->id}", ['gate_code' => 'G1', 'name' => 'G1', 'gate_type' => 'entry', 'status' => 'active', 'venue_zone_id' => $s->mainZone->id])
        ->assertSessionHasErrors('venue_zone_id');
    $this->actingAs($admin)->put("/events/{$s->event->id}/seat-groups/{$s->vip->id}", ['code' => 'VIP', 'name' => 'VIP', 'capacity' => 5, 'status' => 'active', 'venue_zone_id' => $s->mainZone->id])
        ->assertSessionHasErrors('venue_zone_id');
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
