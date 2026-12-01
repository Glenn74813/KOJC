<?php

use App\Actions\Tickets\SeatGroupCapacity;
use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use Illuminate\Support\Facades\DB;
use Tests\Support\Scenario;

it('never allocates beyond seat-group capacity', function () {
    $s = Scenario::make();
    $issued = 0;
    for ($i = 0; $i < 8; $i++) {
        try {
            $s->ticket($s->vip, $s->vipType);
            $issued++;
        } catch (CapacityExceeded) {
        }
    }
    expect($issued)->toBe(5)->and($s->vip->fresh()->allocated_count)->toBe(5);
});

it('frees capacity when a ticket is cancelled', function () {
    $s = Scenario::make();
    $tickets = collect(range(1, 5))->map(fn () => $s->ticket($s->vip, $s->vipType));
    app(TicketService::class)->changeStatus($tickets[0], 'cancelled', 'test');

    expect($s->vip->fresh()->allocated_count)->toBe(4);
    $s->ticket($s->vip, $s->vipType);
    expect($s->vip->fresh()->allocated_count)->toBe(5);
});

it('reconciles a drifted counter from the tickets table', function () {
    $s = Scenario::make();
    $s->ticket($s->vip, $s->vipType);
    DB::table('seat_groups')->where('id', $s->vip->id)->update(['allocated_count' => 4]);

    expect(app(SeatGroupCapacity::class)->reconcile($s->vip->id))->toBe(1);
});
