<?php

use App\Models\Registration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\Scenario;

$person = ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => '09171234567'];

beforeEach(fn () => config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret-key']));

it('shows the site key on the public forms only when Turnstile is set up', function () {
    $s = Scenario::make();
    $this->get("/e/{$s->event->slug}")->assertInertia(fn ($p) => $p->where('turnstile_site_key', 'site-key'));
    $this->get("/e/{$s->event->slug}/resend")->assertInertia(fn ($p) => $p->where('turnstile_site_key', 'site-key'));

    config(['services.turnstile.secret_key' => null]);
    $this->get("/e/{$s->event->slug}")->assertInertia(fn ($p) => $p->where('turnstile_site_key', null));
});

it('refuses registration without a passed human check', function () use ($person) {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);
    $s = Scenario::make();

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true])
        ->assertSessionHasErrors(['turnstile' => 'Please complete the "Verify you are human" check.', 'human']);
    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'turnstile' => 'bot-token'])
        ->assertSessionHasErrors('turnstile');
    expect(Registration::count())->toBe(0);
});

it('registers when Cloudflare confirms the token', function () use ($person) {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    $s = Scenario::make();

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'turnstile' => 'good-token', 'human' => true])->assertSessionHasNoErrors();
    expect(Registration::count())->toBe(1);
    Http::assertSent(fn (HttpRequest $r) => $r['secret'] === 'secret-key' && $r['response'] === 'good-token');
});

it('fails closed when Cloudflare cannot be reached', function () use ($person) {
    Http::fake(['challenges.cloudflare.com/*' => fn () => throw new ConnectionException('timeout')]);
    $s = Scenario::make();

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'turnstile' => 'token'])->assertSessionHasErrors('turnstile');
    expect(Registration::count())->toBe(0);
});

it('protects ticket re-sends too', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    $s = Scenario::make();

    $this->post("/e/{$s->event->slug}/resend", ['contact' => '09171234567'])->assertSessionHasErrors('turnstile');
    $this->post("/e/{$s->event->slug}/resend", ['contact' => '09171234567', 'turnstile' => 'good-token', 'human' => true])->assertSessionHas('success');
});

it('requires the "I\'m not a robot" tick even when Cloudflare passes the check silently', function () use ($person) {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
    $s = Scenario::make();

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'turnstile' => 'good-token'])
        ->assertSessionHasErrors(['human' => 'Tick "I\'m not a robot" to continue.']);
    expect(Registration::count())->toBe(0);
});
