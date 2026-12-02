<?php

use App\Models\Registration;
use Tests\Support\Scenario;

$person = fn (string $phone) => ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => $phone];

it('lets many people behind one IP register (shared mobile network or Wi-Fi)', function () use ($person) {
    $s = Scenario::make();
    foreach (range(1, 40) as $i) {
        $this->post("/e/{$s->event->slug}", ['leader' => $person(sprintf('0917%07d', $i)), 'consent' => true])->assertSessionHasNoErrors();
    }
    expect(Registration::count())->toBe(40);
});

it('stops one mobile number from repeating, with a message on the form', function () use ($person) {
    $s = Scenario::make();
    foreach (range(1, 5) as $i) {
        $this->post("/e/{$s->event->slug}", ['leader' => $person('09171234567')])->assertSessionHasErrors('consent');
    }
    $this->post("/e/{$s->event->slug}", ['leader' => $person('09171234567'), 'consent' => true])
        ->assertSessionHasErrors(['leader.phone' => 'Too many attempts. Please wait a minute and try again.']);
    expect(Registration::count())->toBe(0);
});

it('still caps one IP address, at a configurable level', function () use ($person) {
    config(['ems.limits.registration_per_ip' => 3]);
    $s = Scenario::make();
    foreach (range(1, 3) as $i) {
        $this->post("/e/{$s->event->slug}", ['leader' => $person(sprintf('0918%07d', $i)), 'consent' => true])->assertSessionHasNoErrors();
    }
    $this->post("/e/{$s->event->slug}", ['leader' => $person('09189999999'), 'consent' => true])->assertSessionHasErrors('leader.phone');
    expect(Registration::count())->toBe(3);
});

it('limits ticket re-sends per contact', function () {
    $s = Scenario::make();
    foreach (range(1, 3) as $i) {
        $this->post("/e/{$s->event->slug}/resend", ['contact' => '09171234567'])->assertSessionHas('success');
    }
    $this->post("/e/{$s->event->slug}/resend", ['contact' => '09171234567'])->assertSessionHasErrors('contact');
    $this->post("/e/{$s->event->slug}/resend", ['contact' => '09170000000'])->assertSessionHas('success');
});
