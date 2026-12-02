<?php

use App\Jobs\TransferTickets;
use App\Models\Ticket;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Scenario;

it('lists tickets by zone with seat and gate', function () {
    $s = Scenario::make();
    $s->ticket();
    $s->ticket($s->ub);
    $this->actingAs(Scenario::admin())->get("/events/{$s->event->id}/tickets?zone={$s->ub->id}")
        ->assertOk()->assertInertia(fn ($p) => $p->has('tickets.data', 1)->where('tickets.data.0.zone', 'Upper Box')->has('zones', 3));
    $this->actingAs(Scenario::admin())->get("/events/{$s->event->id}/registrations?zone={$s->ub->id}")
        ->assertInertia(fn ($p) => $p->where('registrations.total', 1));
});

it('moves selected tickets or a whole zone to another zone, with new seats and QR codes', function () {
    $s = Scenario::make();
    $s->numbered($s->ubZone);
    $a = $s->ticket();
    $b = $s->ticket();
    $c = $s->ticket();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/tickets/bulk-move";

    $this->actingAs($admin)->post($url, ['scope' => 'selected', 'ticket_ids' => [$a->id], 'to_zone_id' => $s->ub->id])->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post($url, ['scope' => 'selected', 'ticket_ids' => [$a->id, $b->id], 'to_zone_id' => $s->ub->id, 'reason' => 'Upgrade'])
        ->assertSessionHas('success');
    expect($a->fresh()->seat_group_id)->toBe($s->ub->id)
        ->and($a->fresh()->seat_label)->toStartWith('UB-')
        ->and($a->fresh()->credential_version)->toBe(2)
        ->and($c->fresh()->seat_group_id)->toBe($s->ga->id);

    // a whole zone; not enough seats is refused without moving anyone
    $this->actingAs($admin)->post($url, ['scope' => 'zone', 'zone_id' => $s->ub->id, 'to_zone_id' => $s->vip->id, 'reason' => 'Swap'])->assertSessionHas('success');
    expect(Ticket::where('seat_group_id', $s->vip->id)->count())->toBe(2);
    foreach (range(1, 4) as $i) {
        $s->ticket();
    }
    $this->actingAs($admin)->post($url, ['scope' => 'zone', 'zone_id' => $s->ga->id, 'to_zone_id' => $s->vip->id, 'reason' => 'Too many'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'only 3 seats left'));
    expect(Ticket::where('seat_group_id', $s->ga->id)->count())->toBe(5);
});

it('changes the printed gate only to gates of the ticket zone', function () {
    $s = Scenario::make();
    $a = $s->ticket();
    $b = $s->ticket();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/tickets/bulk-gate";

    $this->actingAs($admin)->post($url, ['scope' => 'selected', 'ticket_ids' => [$a->id, $b->id], 'gate_id' => $s->g4->id, 'reason' => 'Balance'])->assertSessionHas('success');
    expect($a->fresh()->assigned_gate_id)->toBe($s->g4->id)->and($b->fresh()->assigned_gate_id)->toBe($s->g4->id);
    $this->actingAs($admin)->post($url, ['scope' => 'selected', 'ticket_ids' => [$a->id], 'gate_id' => $s->g1->id, 'reason' => 'x'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'does not admit'));
});

it('runs large transfers in the background', function () {
    Queue::fake();
    $s = Scenario::make();
    $s->ga->update(['capacity' => 2000]);
    $ids = collect(range(1, 301))->map(fn () => $s->ticket()->id)->all();
    $s->ub->update(['capacity' => 400]);
    $this->actingAs(Scenario::admin())->post("/events/{$s->event->id}/tickets/bulk-move", ['scope' => 'selected', 'ticket_ids' => $ids, 'to_zone_id' => $s->ub->id, 'reason' => 'Big move'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'in the background'));
    Queue::assertPushed(TransferTickets::class);
});
