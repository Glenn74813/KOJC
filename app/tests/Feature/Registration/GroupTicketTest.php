<?php

use App\Actions\Registration\ManageRegistration;
use App\Actions\Tickets\TicketService;
use App\Actions\Tickets\TicketTransfers;
use App\Jobs\DeliverTicketCredential;
use App\Mail\TicketMail;
use App\Models\CheckinEvent;
use App\Models\CredentialDelivery;
use App\Models\Registration;
use App\Models\TicketAdmission;
use App\Services\Messaging\SmsGateway;
use App\Support\PhoneNumber;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

/** Captures the numbers texted (queue runs synchronously in tests). */
function fakeSms(): ArrayObject
{
    $sent = new ArrayObject;
    app()->bind(SmsGateway::class, fn () => new class($sent) implements SmsGateway
    {
        public function __construct(private ArrayObject $sent) {}

        public function send(string $to, string $message): string
        {
            $this->sent[] = $to;

            return 'fake';
        }

        public function name(): string
        {
            return 'fake';
        }
    });

    return $sent;
}

function registerGroup(Scenario $s): Registration
{
    test()->post("/e/{$s->event->slug}", [
        'leader' => ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => '09171234567', 'email' => 'ana@example.com'],
        'members' => [['first_name' => 'Ben', 'last_name' => 'Reyes'], ['first_name' => 'Cara', 'last_name' => 'Reyes']],
        'consent' => true,
    ])->assertSessionHasNoErrors();

    return Registration::latest('id')->firstOrFail();
}

it('sends a group one ticket: the leader\'s, which lists everyone', function () {
    $s = Scenario::make();
    $reg = registerGroup($s);

    expect($reg->tickets()->where('tickets.status', 'active')->count())->toBe(3) // seats and capacity per person
        ->and(CredentialDelivery::count())->toBe(1)
        ->and(CredentialDelivery::first()->ticket->attendee_id)->toBe($reg->leader_attendee_id);

    $done = URL::signedRoute('public.done', ['event' => $s->event->slug, 'registration' => $reg->reference_code]);
    $this->get($done)->assertInertia(fn ($p) => $p->has('tickets', 1)->has('group', 3)->where('group.0.name', 'Ana Reyes'));

    $leaderTicket = $reg->tickets()->where('tickets.attendee_id', $reg->leader_attendee_id)->first();
    $this->get(URL::signedRoute('tickets.public', ['ticket' => $leaderTicket->id]))
        ->assertOk()->assertSee('Group ticket – admits 3 people')->assertSee('Ben Reyes')->assertSee('Cara Reyes');
});

it('keeps one ticket per person for individuals', function () {
    $s = Scenario::make();
    $this->post("/e/{$s->event->slug}", ['leader' => ['first_name' => 'Solo', 'last_name' => 'Cruz', 'phone' => '09179998888'], 'consent' => true]);

    expect(CredentialDelivery::count())->toBe(1);
    $ticket = Registration::first()->tickets()->first();
    $this->get(URL::signedRoute('tickets.public', ['ticket' => $ticket->id]))->assertOk()->assertDontSee('Group ticket');
});

it('tells phones which tickets form a group and who holds the QR', function () {
    $s = Scenario::make();
    $reg = registerGroup($s);
    $phone = FakePhone::enrolled($this, $s);

    $r = $phone->call('GET', '/api/device/v1/tickets')->assertOk();
    $cols = array_flip($r->json('columns'));
    $rows = collect($r->json('rows'))->keyBy(0);
    $leader = $reg->tickets()->where('tickets.attendee_id', $reg->leader_attendee_id)->value('tickets.id');

    expect($rows)->toHaveCount(3)
        ->and($rows->pluck($cols['group_id'])->unique()->all())->toBe([$reg->id])
        ->and($rows->filter(fn ($row) => $row[$cols['group_leader']])->keys()->all())->toBe([$leader]);
});

it('accepts admissions made from the group list', function () {
    $s = Scenario::make();
    $reg = registerGroup($s);
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $events = $reg->tickets()->get()->map(fn ($t) => $phone->scan([
        'event_id' => $s->event->id, 'ticket_id' => $t->id, 'result_code' => 'VALID', 'input_method' => 'group_list', 'scanned_gate_id' => $s->g3->id,
    ]))->all();

    $phone->call('POST', '/api/device/v1/checkins', ['events' => $events])->assertOk()->assertJsonCount(3, 'acked');
    expect(CheckinEvent::where('input_method', 'group_list')->count())->toBe(3)
        ->and(TicketAdmission::where('state', 'inside')->count())->toBe(3);
});

it('sends nobody a member-only QR when tickets are moved, and resends the group QR to a member who asks', function () {
    $s = Scenario::make();
    $reg = registerGroup($s);
    $reg->attendees()->where('first_name', 'Ben')->first()->update(['phone' => '09170001111']);
    $newSince = function (array $before) {
        return CredentialDelivery::whereNotIn('id', $before)->with('ticket')->get();
    };

    // a bulk move with "notify" reaches the leader's ticket only
    $before = CredentialDelivery::pluck('id')->all();
    app(TicketTransfers::class)->move($reg->tickets()->pluck('tickets.id'), $s->ub, 'move', true);
    expect($newSince($before)->pluck('ticket.attendee_id')->unique()->values()->all())->toBe([$reg->leader_attendee_id]);

    // a member asking for a resend gets the group's QR (the leader's ticket), at the member's own number
    $texted = fakeSms();
    $before = CredentialDelivery::pluck('id')->all();
    $this->post("/e/{$s->event->slug}/resend", ['contact' => '09170001111'])->assertSessionHas('success');
    $sent = $newSince($before);
    expect($sent)->toHaveCount(1)
        ->and($sent->first()->ticket->attendee_id)->toBe($reg->leader_attendee_id)
        ->and($sent->first()->destination_masked)->toBe('0917***1111')
        ->and($sent->first()->fresh()->status)->toBe('sent')
        ->and(collect($texted)->map(fn ($n) => PhoneNumber::normalize($n))->all())->toBe([PhoneNumber::normalize('09170001111')]); // really to the member
});

it('passes the group ticket to the next member who can be reached when the leader\'s ticket is cancelled', function () {
    $s = Scenario::make();
    $reg = registerGroup($s); // Ana (leader, phone+email), Ben and Cara (no contact)
    $cara = $reg->attendees()->where('first_name', 'Cara')->first();
    $cara->update(['phone' => '09170002222']);
    $leaderTicket = $reg->tickets()->where('tickets.attendee_id', $reg->leader_attendee_id)->first();

    $this->actingAs(Scenario::admin())->post("/events/{$s->event->id}/tickets/{$leaderTicket->id}/status", ['status' => 'cancelled', 'reason' => 'cannot come'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'The group ticket now belongs to Cara Reyes') && str_contains($m, '0917***2222'));
    expect($reg->fresh()->leader_attendee_id)->toBe($cara->id);

    // her ticket cancelled before the delayed send goes out: nothing is texted to her
    $texted = fakeSms();
    $caraTicket = $reg->tickets()->where('tickets.attendee_id', $cara->id)->first();
    app(TicketService::class)->changeStatus($caraTicket, 'cancelled', 'cannot come either');
    $pending = CredentialDelivery::where('ticket_id', $caraTicket->id)->first();
    $pending->update(['status' => 'queued', 'sent_at' => null]); // tests run jobs at once; in production it waits 2 minutes
    (new DeliverTicketCredential($pending->id))->handle(app(SmsGateway::class));
    expect($pending->fresh()->status)->toBe('skipped')->and(count($texted))->toBe(0);

    // cancelling the whole registration hands nothing on
    $deliveries = CredentialDelivery::count();
    app(ManageRegistration::class)->cancel($reg->fresh(), 'event changed');
    expect(CredentialDelivery::count())->toBe($deliveries);
});

it('says honestly what happened when a group member\'s ticket is moved or reissued', function () {
    $s = Scenario::make();
    $reg = registerGroup($s);
    $ben = $reg->tickets()->whereHas('attendee', fn ($q) => $q->where('first_name', 'Ben'))->first();
    $this->actingAs(Scenario::admin());

    $this->post("/events/{$s->event->id}/tickets/{$ben->id}/move", ['seat_group_id' => $s->ub->id, 'reason' => 'family request'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'the group ticket stays the same'));
    $this->post("/events/{$s->event->id}/tickets/{$ben->id}/reissue", ['reason' => 'forwarded'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'no phone or email to send it to'));
});

it('greets a group member by their own name when they ask for the group ticket by email', function () {
    Mail::fake();
    $s = Scenario::make();
    $this->post("/e/{$s->event->slug}", [
        'leader' => ['first_name' => 'Juan', 'last_name' => 'Cruz', 'phone' => '09171234567', 'email' => 'juan@example.com'],
        'members' => [['first_name' => 'Maria', 'last_name' => 'Cruz', 'email' => 'maria@example.com']],
        'consent' => true,
    ])->assertSessionHasNoErrors();
    $this->post("/e/{$s->event->slug}/resend", ['contact' => 'maria@example.com']);

    Mail::assertSent(TicketMail::class, fn ($m) => $m->hasTo('maria@example.com') && $m->greetName === 'Maria');
});

it('accepts scans of a ticket code typed on the phone', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $scan = $phone->scan(['event_id' => $s->event->id, 'ticket_id' => $ticket->id, 'result_code' => 'VALID', 'input_method' => 'manual_code', 'scanned_gate_id' => $s->g3->id]);

    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$scan]])->assertOk()->assertJson(['acked' => [$scan['id']]]);
});
