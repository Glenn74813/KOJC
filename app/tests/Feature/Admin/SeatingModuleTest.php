<?php

use App\Actions\Registration\ApproveRegistration;
use App\Actions\Setup\EventSeating;
use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\Gate;
use App\Models\Registration;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
use App\Models\Venue;
use App\Models\VenueGate;
use App\Models\VenueSeat;
use App\Models\VenueZone;
use App\Services\Devices\TicketFeed;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

/** Configuration -> Venues & seating (venues, zones, seats, gates) and an event's Seating tab. */
function groupOf(Event $event, string $code): SeatGroup
{
    return SeatGroup::where('event_id', $event->id)->where('code', $code)->firstOrFail();
}

// ---------------------------------------------------------------- venues

it('adds, edits and deletes venues, refusing to delete one with events', function () {
    $admin = Scenario::admin();
    $this->actingAs($admin)->post('/config/venues', ['name' => 'Hall', 'approved_capacity' => 500])->assertRedirect();
    $hall = Venue::where('name', 'Hall')->firstOrFail();
    $this->actingAs($admin)->put("/config/venues/{$hall->id}", ['name' => 'Big Hall', 'approved_capacity' => 600])->assertSessionHasNoErrors();
    expect($hall->fresh()->name)->toBe('Big Hall');

    $s = Scenario::make();
    $this->actingAs($admin)->delete("/config/venues/{$s->event->venue_id}")->assertSessionHas('error');
    $this->actingAs($admin)->delete("/config/venues/{$hall->id}")->assertSessionHas('success');
    expect(Venue::find($hall->id))->toBeNull();
});

// ---------------------------------------------------------------- zones

it('creates numbered zones with seat records and free zones with a seat count, within the venue capacity', function () {
    $admin = Scenario::admin();
    $venue = Venue::factory()->create(['approved_capacity' => 1000]);
    $event = Event::factory()->create(['venue_id' => $venue->id]);

    $this->actingAs($admin)->post('/config/zones', ['venue_id' => $venue->id, 'code' => 'GA', 'name' => 'General', 'seat_numbering' => 'numbered', 'capacity' => 120])
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('/config/zones', ['venue_id' => $venue->id, 'code' => 'FL', 'name' => 'Floor', 'seat_numbering' => 'free', 'capacity' => 800])
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('/config/zones', ['venue_id' => $venue->id, 'code' => 'XX', 'name' => 'Too big', 'seat_numbering' => 'free', 'capacity' => 81])
        ->assertSessionHasErrors('capacity');

    $ga = VenueZone::where('code', 'GA')->firstOrFail();
    expect($ga->capacity)->toBe(120)
        ->and($ga->seats()->count())->toBe(120)
        ->and($ga->seats()->orderBy('number')->first()->label)->toBe('GA-001')
        ->and($ga->seats()->orderByDesc('number')->first()->label)->toBe('GA-120')
        // every open event got one seat group per zone, following the zone
        ->and(groupOf($event, 'GA')->capacity)->toBe(120)
        ->and(groupOf($event, 'GA')->numbered)->toBeTrue()
        ->and(groupOf($event, 'FL')->capacity)->toBe(800)
        ->and(groupOf($event, 'FL')->numbered)->toBeFalse();
});

it('edits zones (seats follow into events, codes relabel seats) and deletes only unused zones', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $zone = fn (VenueZone $z, array $over) => $this->actingAs($admin)->put("/config/zones/{$z->id}",
        $over + ['venue_id' => $z->venue_id, 'code' => $z->code, 'name' => $z->name, 'seat_numbering' => $z->seat_numbering, 'capacity' => $z->capacity]);

    $zone($s->ubZone, ['capacity' => 250])->assertSessionHasNoErrors();
    expect(groupOf($s->event, 'UB')->capacity)->toBe(250);

    // can't go below tickets issued
    foreach (range(1, 3) as $i) {
        $s->ticket($s->vip, $s->vipType);
    }
    $zone($s->vipZone->fresh(), ['capacity' => 2])->assertSessionHasErrors('capacity');

    // switching to numbered numbers the seats; a code change relabels them; the mode can't change once tickets exist
    $zone($s->ubZone->fresh(), ['seat_numbering' => 'numbered', 'capacity' => 250])->assertSessionHasNoErrors();
    expect(VenueSeat::where('venue_zone_id', $s->ubZone->id)->count())->toBe(250);
    $zone($s->ubZone->fresh(), ['code' => 'UPB'])->assertSessionHasNoErrors();
    expect(VenueSeat::where('venue_zone_id', $s->ubZone->id)->orderBy('number')->value('label'))->toBe('UPB-001')
        ->and(groupOf($s->event, 'UPB')->numbered)->toBeTrue();
    $zone($s->vipZone->fresh(), ['seat_numbering' => 'numbered'])->assertSessionHasErrors('seat_numbering');

    // delete: refused with gates or tickets, allowed when unused (its event seating goes with it)
    $this->actingAs($admin)->delete("/config/zones/{$s->vipZone->id}")->assertSessionHas('error');
    $empty = $s->event->venue->zones()->create(['code' => 'EMPTY', 'name' => 'Empty', 'capacity' => 0]);
    app(EventSeating::class)->sync($s->event);
    expect(SeatGroup::where('venue_zone_id', $empty->id)->exists())->toBeTrue();
    $this->actingAs($admin)->delete("/config/zones/{$empty->id}")->assertSessionHas('success');
    expect(SeatGroup::where('venue_zone_id', $empty->id)->exists())->toBeFalse();
});

// ---------------------------------------------------------------- seats

it('adds seat ranges, edits and blocks seats, and refuses to block or delete seats on tickets', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $s->numbered($s->ubZone); // UB: seats 1..300
    $ub = $s->ubZone->fresh();

    // the venue is full (1,305 approved, 1,305 in zones): adding seats needs room
    $s->event->venue->update(['approved_capacity' => 1305]);
    $this->actingAs($admin)->post('/config/seats', ['zone_id' => $ub->id, 'from' => 301, 'to' => 310])->assertSessionHasErrors('to');
    $s->event->venue->update(['approved_capacity' => 2000]);
    $this->actingAs($admin)->post('/config/seats', ['zone_id' => $ub->id, 'from' => 295, 'to' => 310])->assertSessionHas('success');
    expect($ub->fresh()->capacity)->toBe(310)->and(groupOf($s->event, 'UB')->capacity)->toBe(310);

    $ticket = $s->ticket($s->ub);
    $held = VenueSeat::findOrFail($ticket->venue_seat_id);
    expect($held->number)->toBe(1);
    $this->actingAs($admin)->put("/config/seats/{$held->id}", ['label' => $held->label, 'status' => 'blocked', 'block_reason' => 'Broken'])->assertSessionHas('error');
    $this->actingAs($admin)->delete("/config/seats/{$held->id}")->assertSessionHas('error');

    $two = VenueSeat::where('venue_zone_id', $ub->id)->where('number', 2)->firstOrFail();
    $this->actingAs($admin)->put("/config/seats/{$two->id}", ['label' => 'UB-002', 'status' => 'blocked'])->assertSessionHasErrors('block_reason');
    $this->actingAs($admin)->put("/config/seats/{$two->id}", ['label' => 'UB-TWO', 'status' => 'blocked', 'block_reason' => 'Broken chair'])->assertSessionHas('success');
    expect($ub->fresh()->capacity)->toBe(309);
    // blocked seats are skipped
    expect($s->ticket($s->ub)->seat_label)->toBe('UB-003');

    // bulk: seats on tickets are skipped
    $this->actingAs($admin)->post('/config/seats/bulk', ['zone_id' => $ub->id, 'from' => 1, 'to' => 10, 'action' => 'block', 'reason' => 'Stage'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, '8 seat(s) blocked') && str_contains($m, '2 seat(s) on tickets were skipped'));
    $this->actingAs($admin)->post('/config/seats/bulk', ['zone_id' => $ub->id, 'from' => 301, 'to' => 310, 'action' => 'delete'])->assertSessionHas('success');
    expect(VenueSeat::where('venue_zone_id', $ub->id)->count())->toBe(300)
        ->and($ub->fresh()->capacity)->toBe(292); // 300 - 8 blocked
});

// ---------------------------------------------------------------- seat numbers on tickets

it('gives tickets in a numbered zone seats in order, consecutive for a group, freed on cancel and reused only at the end', function () {
    $s = Scenario::make();
    $s->numbered($s->vipZone); // VIP: seats 1..5

    $first = $s->ticket($s->vip, $s->vipType);
    expect($first->seat_label)->toBe('VIP-1');

    $leader = $s->attendee();
    $member = Attendee::factory()->create(['event_id' => $s->event->id, 'registration_id' => $leader->registration_id]);
    $tickets = app(TicketService::class);
    $a = $tickets->issue($leader, $s->vipType, $s->vip);
    $b = $tickets->issue($member, $s->vipType, $s->vip);
    expect([$a->seat_label, $b->seat_label])->toBe(['VIP-2', 'VIP-3']);

    $tickets->changeStatus($a, 'cancelled', 'test');
    expect($a->fresh()->venue_seat_id)->toBeNull()->and($a->fresh()->seat_label)->toBe('VIP-2');
    expect($s->ticket($s->vip, $s->vipType)->seat_label)->toBe('VIP-4');
    expect($s->ticket($s->vip, $s->vipType)->seat_label)->toBe('VIP-5');
    expect($s->ticket($s->vip, $s->vipType)->seat_label)->toBe('VIP-2'); // freed seat, after the end
    expect(fn () => $s->ticket($s->vip, $s->vipType))->toThrow(CapacityExceeded::class);

    // the database never lets two active tickets hold one seat
    expect(fn () => DB::table('tickets')->where('id', $b->id)->update(['venue_seat_id' => $first->venue_seat_id]))->toThrow(QueryException::class);

    // moving to a free-seating zone drops the seat; scanners and the ticket page get it
    $moved = $tickets->moveSeatGroup($first->fresh(), $s->ga);
    expect($moved->venue_seat_id)->toBeNull()->and($moved->seat_label)->toBeNull();
    $row = collect(app(TicketFeed::class)->page($s->event, null, 100)['rows'])->firstWhere(0, $b->id);
    expect($row[10])->toBe('VIP-3');
});

it('lets attendees choose a zone open for online registration, kept through approval', function () {
    $s = Scenario::make();
    $person = fn (string $phone) => ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => $phone];

    // the chosen zone is used
    $this->post("/e/{$s->event->slug}", ['seat_group_id' => $s->ub->id, 'leader' => $person('09171110001'), 'consent' => true])->assertSessionHasNoErrors();
    expect(Registration::latest('created_at')->first()->tickets()->first()->seat_group_id)->toBe($s->ub->id);

    // a zone closed for online registration (or another event's) is refused
    $s->vip->update(['allow_online' => false]);
    $this->post("/e/{$s->event->slug}", ['seat_group_id' => $s->vip->id, 'leader' => $person('09171110002'), 'consent' => true])->assertSessionHasErrors('seat_group_id');

    // with approval required, the choice waits on the registration
    $s->form->update(['requires_approval' => true]);
    $this->post("/e/{$s->event->slug}", ['seat_group_id' => $s->ub->id, 'leader' => $person('09171110003'), 'consent' => true]);
    $pending = Registration::where('status', 'pending')->firstOrFail();
    expect($pending->seat_group_id)->toBe($s->ub->id);
    app(ApproveRegistration::class)->handle($pending);
    expect($pending->fresh()->tickets()->first()->seat_group_id)->toBe($s->ub->id);

    // the Seating tab switch; no zone open online = registration not open
    $this->actingAs(Scenario::admin())->put("/events/{$s->event->id}/seating/{$s->ga->id}", ['status' => 'active', 'follows_zone' => true, 'allow_walkin' => true, 'allow_online' => false])
        ->assertSessionHasNoErrors();
    expect($s->ga->fresh()->allow_online)->toBeFalse();
    $s->ub->update(['allow_online' => false]);
    expect($s->event->fresh()->registrationProblems())->toContain('No zone is open for online registration (Seating tab → Online registration).');
});

// ---------------------------------------------------------------- gates

it('keeps a gate list that venues assign from, once per venue, renamed everywhere', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();

    $this->actingAs($admin)->post('/config/gates', ['code' => 'G9', 'name' => 'North', 'gate_type' => 'entry'])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('/config/gates', ['code' => 'G9', 'name' => 'Dup', 'gate_type' => 'entry'])->assertSessionHasErrors('code');
    $g9 = Gate::where('code', 'G9')->firstOrFail();
    $assign = fn (array $over) => $over + ['venue_id' => $s->event->venue_id, 'gate_id' => $g9->id, 'status' => 'active', 'venue_zone_id' => $s->ubZone->id];

    // only gates of the list, each once per venue
    $this->actingAs($admin)->post('/config/gate-assignments', $assign(['gate_id' => 'nope']))->assertSessionHasErrors('gate_id');
    $this->actingAs($admin)->post('/config/gate-assignments', $assign(['venue_zone_id' => null]))->assertSessionHasErrors('venue_zone_id');
    $this->actingAs($admin)->post('/config/gate-assignments', $assign([]))->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('/config/gate-assignments', $assign([]))->assertSessionHasErrors('gate_id');
    // the same gate can be used at another venue
    $other = Venue::factory()->create();
    $otherZone = $other->zones()->create(['code' => 'X', 'name' => 'X', 'capacity' => 10]);
    $this->actingAs($admin)->post('/config/gate-assignments', ['venue_id' => $other->id, 'gate_id' => $g9->id, 'status' => 'active', 'venue_zone_id' => $otherZone->id])
        ->assertSessionHasNoErrors();

    // renaming in the list renames the assignments and the event's copy; deleting an unused gate removes it everywhere
    $this->actingAs($admin)->put("/config/gates/{$g9->id}", ['code' => 'N1', 'name' => 'North Gate', 'gate_type' => 'entry'])->assertSessionHasNoErrors();
    expect(VenueGate::where('gate_id', $g9->id)->pluck('gate_code')->unique()->all())->toBe(['N1'])
        ->and(EventGate::where('event_id', $s->event->id)->where('gate_code', 'N1')->value('name'))->toBe('North Gate');
    $this->actingAs($admin)->delete("/config/gates/{$g9->id}")->assertSessionHas('success');
    expect(Gate::find($g9->id))->toBeNull()->and(VenueGate::where('gate_id', $g9->id)->exists())->toBeFalse()
        ->and(EventGate::where('gate_code', 'N1')->exists())->toBeFalse();
});

it('deletes an assigned gate by moving its tickets to another gate of the zone, but keeps gates with scans or no alternative', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $tickets = collect(range(1, 4))->map(fn () => $s->ticket()); // GA: G3 / G4
    $g3Master = VenueGate::findOrFail($s->g3->venue_gate_id)->gate_id;
    $g4Master = VenueGate::findOrFail($s->g4->venue_gate_id)->gate_id;
    $g2Master = VenueGate::findOrFail($s->g2->venue_gate_id)->gate_id;

    // G4 has a scan record: refused, so the record keeps its gate
    $phone = FakePhone::enrolled($this, $s, $s->g4);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$phone->scan([
        'event_id' => $s->event->id, 'ticket_id' => $tickets[0]->id, 'result_code' => 'VALID', 'scanned_gate_id' => $s->g4->id,
    ])]])->assertOk();
    $this->actingAs($admin)->delete("/config/gates/{$g4Master}")->assertSessionHas('error');
    expect(Gate::find($g4Master))->not->toBeNull();

    // G2 is the only entry gate of Upper Box and a ticket shows it: refused
    $s->ticket($s->ub);
    $this->actingAs($admin)->delete("/config/gates/{$g2Master}")->assertSessionHas('error');

    // G3: deleted, its tickets now show G4
    $this->actingAs($admin)->delete("/config/gates/{$g3Master}")->assertSessionHas('success');
    expect(Gate::find($g3Master))->toBeNull()
        ->and(EventGate::find($s->g3->id))->toBeNull()
        ->and($tickets->map(fn ($t) => $t->fresh()->assigned_gate_id)->unique()->values()->all())->toBe([$s->g4->id]);
});

it('adds assigned gates to every open event, moves and switches them off with printed gates following', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $closed = Event::factory()->create(['venue_id' => $s->event->venue_id, 'status' => 'closed']);
    $venueId = $s->event->venue_id;
    $master = Gate::create(['code' => 'G9', 'name' => 'North', 'gate_type' => 'entry']);
    $gate = fn (array $over) => $over + ['venue_id' => $venueId, 'gate_id' => $master->id, 'status' => 'active', 'venue_zone_id' => $s->ubZone->id];

    $this->actingAs($admin)->post('/config/gate-assignments', $gate([]))->assertSessionHasNoErrors();
    $g9 = EventGate::where('event_id', $s->event->id)->where('gate_code', 'G9')->firstOrFail();
    expect(SeatGroupGateAccess::where('seat_group_id', $s->ub->id)->where('gate_id', $g9->id)->exists())->toBeTrue()
        ->and($closed->gates()->where('gate_code', 'G9')->exists())->toBeFalse();

    // UB tickets alternate G2 / G9; moving G9 to GA moves its access and the tickets that show it
    $tickets = collect(range(1, 4))->map(fn () => $s->ticket($s->ub));
    expect($tickets->pluck('assigned_gate_id')->unique()->count())->toBe(2);
    $vg9 = VenueGate::where('gate_code', 'G9')->firstOrFail();
    $this->actingAs($admin)->put("/config/gate-assignments/{$vg9->id}", $gate(['venue_zone_id' => $s->mainZone->id]))->assertSessionHasNoErrors();
    expect(SeatGroupGateAccess::where('seat_group_id', $s->ub->id)->where('gate_id', $g9->id)->whereNull('effective_until')->exists())->toBeFalse()
        ->and(SeatGroupGateAccess::where('seat_group_id', $s->ga->id)->where('gate_id', $g9->id)->exists())->toBeTrue()
        ->and($tickets->map(fn ($t) => $t->fresh()->assigned_gate_id)->unique()->all())->toBe([$s->g2->id]);

    // switched off at the venue: off in the event, can't be switched on there, GA tickets move to G3/G4
    $ga = $s->ticket();
    $this->actingAs($admin)->put("/config/gate-assignments/{$vg9->id}", $gate(['venue_zone_id' => $s->mainZone->id, 'status' => 'inactive']));
    expect($g9->fresh()->status)->toBe('inactive')->and($ga->fresh()->assigned_gate_id)->not->toBe($g9->id);
    $this->actingAs($admin)->put("/events/{$s->event->id}/gates/{$g9->id}/status", ['status' => 'active'])->assertSessionHas('error');

    // unassign: refused when used, allowed when unused (the gate stays in the list)
    $this->actingAs($admin)->delete("/config/gate-assignments/{$s->g2->venue_gate_id}")->assertSessionHas('error');
    $this->actingAs($admin)->delete("/config/gate-assignments/{$vg9->id}")->assertSessionHas('success');
    expect(EventGate::find($g9->id))->toBeNull()->and($master->fresh())->not->toBeNull();
});

// ---------------------------------------------------------------- event Seating tab

it('sets seats, walk-ins and on/off per zone for one event', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/seating/{$s->ub->id}";

    $this->actingAs($admin)->put($url, ['status' => 'active', 'follows_zone' => false, 'capacity' => 301, 'allow_walkin' => false])->assertSessionHasErrors('capacity');
    $this->actingAs($admin)->put($url, ['status' => 'active', 'follows_zone' => false, 'capacity' => 120, 'allow_walkin' => true])->assertSessionHasNoErrors();
    expect($s->ub->fresh()->capacity)->toBe(120)->and($s->ub->fresh()->allow_walkin)->toBeTrue();
    // the venue's change no longer moves an event that set its own seats
    $s->ubZone->update(['capacity' => 280]);
    app(EventSeating::class)->sync($s->event);
    expect($s->ub->fresh()->capacity)->toBe(120);

    $this->actingAs($admin)->put($url, ['status' => 'active', 'follows_zone' => true, 'allow_walkin' => false]);
    expect($s->ub->fresh()->capacity)->toBe(280);

    $s->ticket($s->ub);
    $this->actingAs($admin)->put($url, ['status' => 'inactive', 'follows_zone' => true])->assertSessionHasErrors('status');
    $this->actingAs($admin)->put("/events/{$s->event->id}/seating/{$s->vip->id}", ['status' => 'inactive', 'follows_zone' => true])->assertSessionHasNoErrors();
    expect($s->vip->fresh()->status)->toBe('inactive');

    $this->actingAs($admin)->get("/events/{$s->event->id}/setup")->assertOk()
        ->assertInertia(fn ($p) => $p->has('zones', 3)->has('zones.0.gates', 3));
});

it('lets a zone in through another zone\'s gate for a time window (emergency), audited and visible to scanners', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/emergency-access";
    $version = $s->event->config_version;

    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->ga->id, 'gate_id' => $s->g2->id, 'effective_until' => now()->addHour()->toIso8601String()])
        ->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->ga->id, 'gate_id' => $s->exit->id, 'effective_until' => now()->addHour()->toIso8601String(), 'reason' => 'x'])
        ->assertSessionHasErrors('effective_until');
    $this->actingAs($admin)->post($url, ['seat_group_id' => $s->ga->id, 'gate_id' => $s->g2->id, 'effective_until' => now()->addHour()->toIso8601String(), 'reason' => 'G3 blocked'])
        ->assertSessionHas('success');
    $row = SeatGroupGateAccess::where('seat_group_id', $s->ga->id)->where('gate_id', $s->g2->id)->firstOrFail();
    expect($row->effective_until)->not->toBeNull()
        ->and($s->event->fresh()->config_version)->toBeGreaterThan($version)
        // emergency gates are never printed on tickets
        ->and($s->ticket()->assigned_gate_id)->not->toBe($s->g2->id);

    // the sync keeps it (temporary rows are left alone) until it is ended
    app(EventSeating::class)->sync($s->event);
    expect(SeatGroupGateAccess::whereKey($row->id)->exists())->toBeTrue();
    $this->actingAs($admin)->delete("{$url}/{$row->id}")->assertSessionHas('success');
    expect($row->fresh()->effective_until->isPast() || $row->fresh()->effective_until->isNow())->toBeTrue();
});

it('creates a new event with the venue\'s zones, gates and hidden ticket types', function () {
    $s = Scenario::make();
    $this->actingAs(Scenario::admin())->post('/events', [
        'venue_id' => $s->event->venue_id, 'name' => 'Rally', 'slug' => 'rally', 'status' => 'registration_open', 'approved_capacity' => 1305,
        'starts_at' => now()->addDays(5)->toIso8601String(), 'ends_at' => now()->addDays(5)->addHours(3)->toIso8601String(),
        'reentry_policy' => 'none', 'duplicate_window_seconds' => 10, 'device_lease_hours' => 12,
    ])->assertSessionHasNoErrors();
    $rally = Event::where('slug', 'rally')->firstOrFail();

    expect($rally->seatGroups()->orderBy('sort_order')->pluck('code')->all())->toBe(['GA', 'UB', 'VIP'])
        ->and($rally->gates()->count())->toBe(5)
        ->and($rally->ticketTypes()->pluck('code')->sort()->values()->all())->toBe(['REG', 'WALKIN'])
        ->and($rally->seatGroups()->where('allow_walkin', true)->exists())->toBeFalse()
        ->and(SeatGroupGateAccess::where('seat_group_id', groupOf($rally, 'GA')->id)->pluck('gate_id')->count())->toBe(2) // G3, G4 (not the exit)
        ->and(SeatGroupGateAccess::where('seat_group_id', groupOf($rally, 'GA')->id)->where('is_primary', true)->count())->toBe(1);
});

it('shows attendees the seats left in each zone that is on', function () {
    $s = Scenario::make();
    $s->ticket(); // GA
    $s->ticket($s->ub);
    $s->vip->update(['status' => 'inactive']);

    $this->get("/e/{$s->event->slug}")->assertInertia(fn ($p) => $p
        ->has('zones', 2)
        ->where('zones.0', ['id' => $s->ga->id, 'name' => 'General Admission', 'code' => 'GA', 'total' => 1000, 'left' => 999, 'numbered' => false, 'walkin' => true, 'online' => true])
        ->where('zones.1.left', 299)->where('zones.1.online', true));
});

it('seats registrations without a chosen zone in the biggest zone open online', function () {
    $s = Scenario::make();
    // GA (1,000) is the biggest; VIP sorts first
    expect($s->event->registrationSeatGroup()->id)->toBe($s->ga->id);
    $s->ga->update(['allow_online' => false]);
    expect($s->event->fresh()->registrationSeatGroup()->id)->toBe($s->ub->id);
});
