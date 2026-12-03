<?php

use App\Actions\Tickets\TicketService;
use App\Models\AdmissionConflict;
use App\Models\AuditLog;
use App\Models\CheckinEvent;
use App\Models\TicketAdmission;
use App\Models\User;
use App\Models\VenueSeat;
use App\Services\Devices\TicketFeed;
use App\Services\Sync\SyncBundle;
use App\Support\AuditDescriber;
use App\Support\Permissions;
use Illuminate\Support\Str;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

function scanOf(FakePhone $phone, Scenario $s, string $ticketId, $gate, string $code = 'VALID', ?int $at = null, ?string $eventId = null): array
{
    return $phone->scan([
        'event_id' => $eventId ?? $s->event->id, 'ticket_id' => $ticketId, 'result_code' => $code, 'scanned_gate_id' => $gate->id,
    ] + ($code === 'EXIT_OK' ? ['direction' => 'out'] : []) + ($at ? ['device_scanned_at' => $at] : []));
}

// ---- gate scanning ----------------------------------------------------------------------------------------------

it('keeps an admission of a ticket this server does not know yet', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $scan = scanOf($phone, $s, strtolower((string) Str::ulid()), $s->g3);

    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$scan]])->assertOk()->assertJson(['acked' => [$scan['id']]]);
    expect(CheckinEvent::find($scan['id']))->not->toBeNull()
        ->and(TicketAdmission::find($scan['ticket_id'])->state)->toBe('inside');
});

it('refuses to admit another event\'s ticket but records the denied attempt', function () {
    $s = Scenario::make();
    $other = Scenario::make();
    $foreign = $other->ticket();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $admit = scanOf($phone, $s, $foreign->id, $s->g3);
    $denied = scanOf($phone, $s, $foreign->id, $s->g3, 'DENIED_WRONG_EVENT');

    $r = $phone->call('POST', '/api/device/v1/checkins', ['events' => [$admit, $denied]])->assertOk();
    expect($r->json('rejected'))->toHaveKey($admit['id'])
        ->and($r->json('acked'))->toBe([$denied['id']])
        ->and(TicketAdmission::find($foreign->id))->toBeNull();
});

it('does not treat an exit scan alone as an admission', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s, $s->exit);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [scanOf($phone, $s, $ticket->id, $s->exit, 'EXIT_OK')]])->assertOk();

    expect(TicketAdmission::find($ticket->id))->toBeNull()
        ->and($phone->call('GET', '/api/device/v1/admissions')->json('rows'))->toBe([]);
});

it('does not flag a late upload when an exit came in between', function () {
    $s = Scenario::make(['reentry_policy' => 'exit_scan_required']);
    $ticket = $s->ticket();
    $a = FakePhone::enrolled($this, $s, $s->g3);
    $b = FakePhone::enrolled($this, $s, $s->g2);
    $t = now()->subMinutes(30)->getTimestampMs();

    // B uploads exit 10:05 and re-entry 10:10 first; A's 10:00 admit arrives last.
    $b->call('POST', '/api/device/v1/checkins', ['events' => [
        scanOf($b, $s, $ticket->id, $s->exit, 'EXIT_OK', $t + 300_000),
        scanOf($b, $s, $ticket->id, $s->g2, 'REENTRY_OK', $t + 600_000),
    ]])->assertOk();
    $a->call('POST', '/api/device/v1/checkins', ['events' => [scanOf($a, $s, $ticket->id, $s->g3, 'VALID', $t)]])->assertOk();

    expect(AdmissionConflict::count())->toBe(0)->and(TicketAdmission::find($ticket->id)->state)->toBe('inside');
});

it('does not move the change cursor past changes that may still be committing', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s);
    $since = $phone->call('GET', '/api/device/v1/tickets')->json('max_seq');

    app(TicketService::class)->changeStatus($ticket, 'cancelled', 'test');
    $r = $phone->call('GET', "/api/device/v1/ticket-changes?since={$since}")->assertOk();
    expect($r->json('rows'))->toHaveCount(1)->and($r->json('max_seq'))->toBe($since); // sent, but asked for again

    $this->travel(TicketFeed::SETTLE_SECONDS + 1)->seconds();
    $r = $phone->call('GET', "/api/device/v1/ticket-changes?since={$since}")->assertOk();
    expect($r->json('max_seq'))->toBeGreaterThan($since);
});

it('keeps the old device credential working until the new one is used', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s);
    $old = $phone->token;
    $lost = $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk()->json('token'); // answer lost on bad Wi-Fi

    $phone->call('GET', '/api/device/v1/config')->assertOk(); // still works with the old one
    $new = $phone->call('POST', '/api/device/v1/credential/rotate')->assertOk()->json('token'); // asks again

    $phone->token = $lost;
    $phone->call('GET', '/api/device/v1/config')->assertStatus(401); // the unused one was withdrawn
    $phone->token = $new;
    $phone->call('GET', '/api/device/v1/config')->assertOk();
    $phone->token = $old;
    $phone->call('GET', '/api/device/v1/config')->assertStatus(401); // replaced once the new one was used
});

// ---- admin --------------------------------------------------------------------------------------------------------

it('signs out a user who was disabled while logged in', function () {
    $staff = Scenario::userWithRole('Event Admin');
    $this->actingAs($staff)->get('/dashboard')->assertOk();

    $staff->update(['status' => 'disabled']);
    $this->get('/dashboard')->assertRedirect('/login');
    $this->assertGuest();
});

it('keeps at least one active Super Admin', function () {
    $admin = Scenario::admin();
    User::role(Permissions::SUPER_ADMIN)->whereKeyNot($admin->id)->each(fn ($u) => $u->removeRole(Permissions::SUPER_ADMIN));
    $payload = ['name' => $admin->name, 'email' => $admin->email, 'status' => 'active', 'roles' => ['Event Admin']];

    $this->actingAs($admin)->put("/config/users/{$admin->id}", $payload)->assertSessionHasErrors('roles');
    expect($admin->fresh()->hasRole(Permissions::SUPER_ADMIN))->toBeTrue();
    $this->put("/config/users/{$admin->id}", ['roles' => [Permissions::SUPER_ADMIN], 'status' => 'disabled'] + $payload)
        ->assertSessionHasErrors();
    expect($admin->fresh()->status)->toBe('active');
});

it('shows the dashboard numbers only to roles that may see them', function () {
    Scenario::make();
    $this->actingAs(Scenario::userWithRole('Vendor'))->get('/dashboard')
        ->assertInertia(fn ($p) => $p->where('events', []));
    $this->actingAs(Scenario::userWithRole('Event Admin'))->get('/dashboard')
        ->assertInertia(fn ($p) => $p->has('events.0.inside'));
});

it('keeps seat labels unique in a venue, in capitals', function () {
    $s = Scenario::make();
    $s->numbered($s->vipZone);
    $seats = VenueSeat::where('venue_zone_id', $s->vipZone->id)->orderBy('number')->get();
    $this->actingAs(Scenario::admin());

    $this->put("/config/seats/{$seats[1]->id}", ['label' => $seats[0]->label, 'status' => 'available'])->assertSessionHasErrors('label');
    $this->put("/config/seats/{$seats[1]->id}", ['label' => 'vip-x2', 'status' => 'available'])->assertSessionHasNoErrors();
    expect($seats[1]->fresh()->label)->toBe('VIP-X2');
});

it('names event gates in device audit entries instead of calling them deleted', function () {
    $s = Scenario::make();
    $log = AuditLog::create(['action' => 'device.reassigned', 'new_values' => ['gate_id' => $s->g3->id], 'origin' => 'cloud']);
    $d = (new AuditDescriber)->describe(collect([$log]))[$log->id];

    expect($d['changes'][0]['to'])->toContain($s->g3->gate_code)->not->toContain('deleted');
});

it('merges the duplicate conflicts both servers raised for one incident', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $make = fn (array $checkins) => AdmissionConflict::create([
        'event_id' => $s->event->id, 'ticket_id' => $ticket->id, 'type' => 'multi_device_admission',
        'checkin_ids' => $checkins, 'device_ids' => ['d1'], 'status' => 'open',
    ]);
    $a = $make(['c1', 'c2']);
    $b = $make(['c2', 'c3']);

    $merge = new ReflectionMethod(SyncBundle::class, 'mergeDuplicateConflicts');
    $merge->invoke(app(SyncBundle::class), $s->event->id);

    $open = AdmissionConflict::where('status', 'open')->get();
    expect($open)->toHaveCount(1)
        ->and($open[0]->id)->toBe(min($a->id, $b->id))
        ->and(collect($open[0]->checkin_ids)->sort()->values()->all())->toBe(['c1', 'c2', 'c3']);
});
