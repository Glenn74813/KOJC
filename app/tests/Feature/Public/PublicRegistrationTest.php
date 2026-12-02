<?php

use App\Jobs\DeliverTicketCredential;
use App\Mail\TicketMail;
use App\Models\Registration;
use App\Models\RegistrationFormField;
use App\Services\Messaging\LogSmsGateway;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\Support\Scenario;

it('registers through the public form, emails the ticket (no SMS when an email is given), and shows the QR page', function () {
    Mail::fake();
    LogSmsGateway::$sent = [];
    $s = Scenario::make();
    RegistrationFormField::create(['form_id' => $s->form->id, 'key' => 'church', 'label' => 'Church', 'type' => 'text', 'is_required' => true]);

    $this->get("/e/{$s->event->slug}")->assertOk();
    $r = $this->post("/e/{$s->event->slug}", [
        'leader' => ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => '0917 123 4567', 'email' => 'ana@example.com', 'custom' => ['church' => 'Davao']],
        'members' => [['first_name' => 'Ben', 'last_name' => 'Reyes', 'custom' => ['church' => 'Davao']]],
        'consent' => true,
    ]);
    $reg = Registration::firstOrFail();
    $r->assertRedirect();
    $this->get($r->headers->get('Location'))->assertOk()->assertSee('an***@example.com');

    expect($reg->status)->toBe('approved')->and($reg->tickets()->count())->toBe(2)
        ->and($reg->leader->custom_fields)->toBe(['church' => 'Davao'])
        ->and(LogSmsGateway::$sent)->toBe([]);
    Mail::assertSent(TicketMail::class, 1);

    $ticket = $reg->tickets()->first();
    $this->get(URL::signedRoute('tickets.public', ['ticket' => $ticket->id]))->assertOk()->assertSee($ticket->short_code)->assertSee('<svg', false)
        ->assertSee('alt="Barcode '.$ticket->short_code.'"', false)->assertSee('data:image/png;base64,', false);
    $this->get("/t/{$ticket->id}")->assertForbidden(); // unsigned link
});

it('validates consent, phone format and required custom fields', function () {
    $s = Scenario::make();
    RegistrationFormField::create(['form_id' => $s->form->id, 'key' => 'church', 'label' => 'Church', 'type' => 'text', 'is_required' => true]);
    $this->post("/e/{$s->event->slug}", ['leader' => ['first_name' => 'A', 'last_name' => 'B', 'phone' => '12345']])
        ->assertSessionHasErrors(['consent', 'leader.phone', 'leader.custom.church']);
    expect(Registration::count())->toBe(0);
});

it('rejects bots filling the honeypot and enforces max group size', function () {
    $s = Scenario::make();
    $s->form->update(['max_group_size' => 2]);
    $base = ['leader' => ['first_name' => 'A', 'last_name' => 'B', 'phone' => '09171112233'], 'consent' => true];
    $this->post("/e/{$s->event->slug}", $base + ['website' => 'spam'])->assertSessionHasErrors('website');
    $this->post("/e/{$s->event->slug}", $base + ['members' => [['first_name' => 'x', 'last_name' => 'y'], ['first_name' => 'x', 'last_name' => 'z']]])
        ->assertSessionHasErrors('members');
});

it('refuses registration when closed', function () {
    $s = Scenario::make(['status' => 'registration_closed']);
    $this->post("/e/{$s->event->slug}", ['leader' => ['first_name' => 'A', 'last_name' => 'B', 'phone' => '09171112233'], 'consent' => true])->assertForbidden();
});

it('rate-limits public registration', function () {
    $s = Scenario::make();
    foreach (range(1, 10) as $i) {
        $this->post("/e/{$s->event->slug}", ['leader' => ['first_name' => 'A', 'last_name' => 'B', 'phone' => '0917000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)], 'consent' => true]);
    }
    $this->post("/e/{$s->event->slug}", ['leader' => ['first_name' => 'A', 'last_name' => 'B', 'phone' => '09179999999'], 'consent' => true])->assertStatus(429);
});

it('resends tickets without revealing whether the contact exists', function () {
    Queue::fake();
    $s = Scenario::make();
    $s->ticket(attendee: ['phone' => '09175550000']);
    $known = $this->post("/e/{$s->event->slug}/resend", ['contact' => '0917 555 0000']);
    $unknown = $this->post("/e/{$s->event->slug}/resend", ['contact' => '09170000000']);

    expect($known->getSession()->get('success'))->toBe($unknown->getSession()->get('success'));
    Queue::assertPushed(DeliverTicketCredential::class, 1);
});

it('renders ticket PDFs in all three formats', function () {
    $s = Scenario::make();
    $t = $s->ticket();
    $admin = Scenario::admin();
    foreach (['ticket', 'badge', 'wristband'] as $format) {
        $res = $this->actingAs($admin)->get("/events/{$s->event->id}/tickets/{$t->id}/pdf?format={$format}")->assertOk();
        expect(substr($res->getContent(), 0, 4))->toBe('%PDF');
    }
});

it('renders the ticket email with the logo and QR as embedded images', function () {
    $s = Scenario::make();
    $t = $s->ticket(attendee: ['email' => 'x@example.com']);
    Mail::to('x@example.com')->send(new TicketMail($t));
    $raw = collect(app('mailer')->getSymfonyTransport()->messages())->last()->toString();

    expect($raw)->toContain('cid:')->toContain('kjc-logo.png')->toContain('ticket-qr.png')->not->toContain('src="data:image');
});
