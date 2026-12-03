<?php

use App\Actions\Registration\ApproveRegistration;
use App\Actions\Registration\ManageRegistration;
use App\Actions\Registration\RegisterAttendees;
use App\Actions\Setup\EventSeating;
use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use App\Models\EventGate;
use App\Models\Registration;
use App\Models\Ticket;
use Illuminate\Validation\ValidationException;
use Tests\Support\Scenario;

$person = fn (string $phone) => ['leader' => ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => $phone], 'consent' => true];

it('leaves no pending registration behind when the zone is full and there is no waitlist', function () use ($person) {
    $s = Scenario::make();
    $s->form->update(['waitlist_enabled' => false]);
    foreach (range(1, 5) as $i) {
        $s->ticket($s->vip, $s->vipType);
    }
    $before = Registration::count();

    expect(fn () => app(RegisterAttendees::class)->handle($s->event, $s->form->fresh(), $person('09171112222'), 'online', null, seatGroup: $s->vip))
        ->toThrow(CapacityExceeded::class);
    expect(Registration::count())->toBe($before);

    // the same number can try another zone straight away
    $reg = app(RegisterAttendees::class)->handle($s->event, $s->form->fresh(), $person('09171112222'), 'online', null, seatGroup: $s->ga);
    expect($reg->status)->toBe('approved');
});

it('issues one set of tickets even when a registration is approved twice', function () use ($person) {
    $s = Scenario::make();
    $s->form->update(['requires_approval' => true]);
    $reg = app(RegisterAttendees::class)->handle($s->event, $s->form->fresh(), $person('09171113333'), 'online', null, seatGroup: $s->ga);
    $stale = Registration::find($reg->id); // a second request that loaded it while still pending

    app(ApproveRegistration::class)->handle($reg);
    expect(app(ApproveRegistration::class)->handle($stale))->toBe('approved');
    expect(Ticket::where('status', 'active')->count())->toBe(1)->and($s->ga->fresh()->allocated_count)->toBe(1);
});

it('refuses to reject a registration that is already approved', function () use ($person) {
    $s = Scenario::make();
    $reg = app(RegisterAttendees::class)->handle($s->event, $s->form, $person('09171114444'), 'online', null, seatGroup: $s->ga);

    expect(fn () => app(ManageRegistration::class)->reject($reg, 'late'))->toThrow(ValidationException::class);
    expect($reg->fresh()->status)->toBe('approved');
});

it('promotes the waitlist zone by zone', function () use ($person) {
    $s = Scenario::make();
    $tickets = collect(range(1, 5))->map(fn () => $s->ticket($s->vip, $s->vipType));
    foreach (range(1, 300) as $i) {
        $s->ticket($s->ub);
    }
    $register = app(RegisterAttendees::class);
    $waitVip = $register->handle($s->event, $s->form, $person('09171115551'), 'online', null, seatGroup: $s->vip);
    $waitUb = $register->handle($s->event, $s->form, $person('09171115552'), 'online', null, seatGroup: $s->ub);
    expect([$waitVip->status, $waitUb->status])->toBe(['waitlisted', 'waitlisted']);

    // a seat frees up in UB only: the UB registration is promoted although the VIP one is ahead in the queue
    app(TicketService::class)->changeStatus(Ticket::where('seat_group_id', $s->ub->id)->first(), 'cancelled', 'test');
    expect(app(ManageRegistration::class)->promoteWaitlist($s->event))->toBe(1);
    expect([$waitVip->fresh()->status, $waitUb->fresh()->status])->toBe(['waitlisted', 'approved']);
});

it('does not move a cancelled ticket', function () {
    $s = Scenario::make();
    $ticket = $s->ticket($s->ga);
    $stale = Ticket::find($ticket->id);
    app(TicketService::class)->changeStatus($ticket, 'cancelled', 'test');

    expect(fn () => app(TicketService::class)->moveSeatGroup($stale, $s->ub, 'move'))->toThrow(ValidationException::class);
    expect($s->ga->fresh()->allocated_count)->toBe(0)->and($s->ub->fresh()->allocated_count)->toBe(0);
});

it('gives tickets a gate again when their zone gets an open entry gate back', function () {
    $s = Scenario::make();
    $tickets = collect(range(1, 6))->map(fn () => $s->ticket($s->ga));
    $gaGates = $s->ga->printableGates()->pluck('id');
    expect($gaGates)->not->toBeEmpty();

    EventGate::whereIn('id', $gaGates)->update(['status' => 'inactive']);
    app(EventSeating::class)->fixPrintedGates($s->event);
    expect(Ticket::whereIn('id', $tickets->pluck('id'))->whereNotNull('assigned_gate_id')->count())->toBe(0);

    EventGate::whereIn('id', $gaGates)->update(['status' => 'active']);
    expect(app(EventSeating::class)->fixPrintedGates($s->event))->toBe(6);
    $printed = Ticket::whereIn('id', $tickets->pluck('id'))->pluck('assigned_gate_id');
    expect($printed->filter()->count())->toBe(6)
        ->and($printed->unique()->diff($gaGates)->all())->toBe([])
        ->and($printed->unique()->count())->toBe(min(6, $gaGates->count())); // spread over the zone's gates
});
