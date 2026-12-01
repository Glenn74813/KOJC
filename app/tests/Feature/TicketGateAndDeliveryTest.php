<?php

use App\Actions\Tickets\TicketService;
use App\Jobs\DeliverTicketCredential;
use App\Models\Attendee;
use App\Models\CredentialDelivery;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Scenario;

it('spreads tickets evenly over the seat group\'s entry gates', function () {
    $s = Scenario::make();
    // GA is admitted by G3 (primary) and G2; the exit gate X1 is never printed.
    $gates = collect(range(1, 6))->map(fn () => $s->ticket()->assigned_gate_id)->all();

    expect($gates)->toBe([$s->g3->id, $s->g2->id, $s->g3->id, $s->g2->id, $s->g3->id, $s->g2->id]);
});

it('gives people who registered together the same gate', function () {
    $s = Scenario::make();
    $leader = $s->attendee();
    $member = Attendee::factory()->create(['event_id' => $s->event->id, 'registration_id' => $leader->registration_id]);
    $tickets = app(TicketService::class);
    $a = $tickets->issue($leader, $s->regular, $s->ga);
    $s->ticket(); // someone else in between
    $b = $tickets->issue($member, $s->regular, $s->ga);

    expect($b->assigned_gate_id)->toBe($a->assigned_gate_id);
});

it('emails tickets when an email is given, and texts only when there is none', function () {
    Queue::fake();
    $s = Scenario::make();
    $both = $s->ticket(attendee: ['email' => 'juan@example.com', 'phone' => '+639171234567'])->load('attendee');
    $phoneOnly = $s->ticket(attendee: ['email' => null, 'phone' => '+639171234568'])->load('attendee');

    DeliverTicketCredential::queueFor($both);
    DeliverTicketCredential::queueFor($phoneOnly);

    expect(CredentialDelivery::where('ticket_id', $both->id)->pluck('channel')->all())->toBe(['email'])
        ->and(CredentialDelivery::where('ticket_id', $phoneOnly->id)->pluck('channel')->all())->toBe(['sms']);
});
