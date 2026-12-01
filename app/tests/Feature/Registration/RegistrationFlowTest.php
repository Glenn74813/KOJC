<?php

use App\Actions\Registration\ApproveRegistration;
use App\Actions\Registration\ManageRegistration;
use App\Actions\Registration\RegisterAttendees;
use App\Jobs\DeliverTicketCredential;
use App\Models\Attendee;
use App\Models\Ticket;
use App\Support\BlindIndex;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\Scenario;

beforeEach(fn () => Queue::fake());

function person(array $o = []): array
{
    return $o + ['first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'phone' => '0917'.random_int(1000000, 9999999), 'email' => null];
}

it('registers an individual and issues a ticket immediately when no approval is needed', function () {
    $s = Scenario::make();
    $reg = app(RegisterAttendees::class)->handle($s->event, $s->form, ['leader' => person(), 'consent' => true]);

    expect($reg->status)->toBe('approved')
        ->and($reg->tickets()->count())->toBe(1)
        ->and($reg->consent_at)->not->toBeNull();
    Queue::assertPushed(DeliverTicketCredential::class, 1);
});

it('registers a group/delegation with one ticket per member', function () {
    $s = Scenario::make();
    $reg = app(RegisterAttendees::class)->handle($s->event, $s->form, [
        'leader' => person(), 'members' => [person(['phone' => null]), person(['phone' => null])], 'consent' => true,
    ], seatGroup: $s->ga);

    expect($reg->type)->toBe('group')->and($reg->attendees()->count())->toBe(3)->and($reg->tickets()->count())->toBe(3);
});

it('encrypts personal data at rest and finds it by blind index', function () {
    $s = Scenario::make();
    app(RegisterAttendees::class)->handle($s->event, $s->form, ['leader' => person(['phone' => '0917 555 1234']), 'consent' => true]);
    $raw = DB::table('attendees')->first();

    expect($raw->phone)->not->toContain('9175551234')
        ->and(Attendee::first()->phone)->toBe('+639175551234')
        ->and(Attendee::where('phone_bidx', BlindIndex::phone('09175551234'))->count())->toBe(1);
});

it('rejects a second registration with the same mobile number', function () {
    $s = Scenario::make();
    app(RegisterAttendees::class)->handle($s->event, $s->form, ['leader' => person(['phone' => '09170000001']), 'consent' => true]);
    app(RegisterAttendees::class)->handle($s->event, $s->form, ['leader' => person(['phone' => '+639170000001']), 'consent' => true]);
})->throws(ValidationException::class);

it('holds registrations for approval when the form requires it', function () {
    $s = Scenario::make();
    $s->form->update(['requires_approval' => true]);
    $reg = app(RegisterAttendees::class)->handle($s->event, $s->form, ['leader' => person(), 'consent' => true]);
    expect($reg->status)->toBe('pending')->and($reg->tickets()->count())->toBe(0);

    app(ApproveRegistration::class)->handle($reg);
    expect($reg->fresh()->status)->toBe('approved')->and($reg->tickets()->count())->toBe(1);
});

it('waitlists when full and promotes in order when capacity frees up', function () {
    $s = Scenario::make();
    $s->ga->update(['capacity' => 2]);
    $register = fn () => app(RegisterAttendees::class)->handle($s->event, $s->form, ['leader' => person(), 'consent' => true], seatGroup: $s->ga);
    $a = $register();
    $b = $register();
    $c = $register();
    $d = $register();

    expect($c->status)->toBe('waitlisted')->and($c->waitlist_position)->toBe(1)
        ->and($d->status)->toBe('waitlisted')->and($d->waitlist_position)->toBe(2);

    app(ManageRegistration::class)->cancel($a, 'changed plans');
    expect(app(ManageRegistration::class)->promoteWaitlist($s->event))->toBe(1)
        ->and($c->fresh()->status)->toBe('approved')
        ->and($d->fresh()->status)->toBe('waitlisted');
});

it('keeps groups all-or-nothing when capacity is short', function () {
    $s = Scenario::make();
    $s->ga->update(['capacity' => 2]);
    $reg = app(RegisterAttendees::class)->handle($s->event, $s->form, [
        'leader' => person(), 'members' => [person(['phone' => null]), person(['phone' => null])], 'consent' => true,
    ], seatGroup: $s->ga);

    expect($reg->status)->toBe('waitlisted')
        ->and(Ticket::count())->toBe(0)
        ->and($s->ga->fresh()->allocated_count)->toBe(0);
});
