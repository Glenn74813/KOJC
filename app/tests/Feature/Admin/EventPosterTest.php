<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Scenario;

it('uploads, replaces and removes an event poster shown on the public pages', function () {
    Storage::fake('local');
    $s = Scenario::make();
    $admin = Scenario::admin();
    $url = "/events/{$s->event->id}/poster";

    $this->actingAs($admin)->post($url, ['poster' => UploadedFile::fake()->create('poster.pdf', 100, 'application/pdf')])->assertSessionHasErrors('poster');
    $this->actingAs($admin)->post($url, ['poster' => UploadedFile::fake()->image('tiny.png', 100, 100)])->assertSessionHasErrors('poster');
    $this->actingAs($admin)->post($url, ['poster' => UploadedFile::fake()->image('boxing.jpg', 800, 1000)])->assertSessionHas('success');
    $first = $s->event->fresh()->poster_path;
    Storage::assertExists($first);

    // public: landing page, registration page and the image itself (no login)
    auth()->logout();
    $posterUrl = $s->event->fresh()->posterUrl();
    $this->get('/')->assertInertia(fn ($p) => $p->where('events.0.poster_url', $posterUrl));
    $this->get("/e/{$s->event->slug}")->assertInertia(fn ($p) => $p->where('event.poster_url', $posterUrl));
    $this->get(parse_url($posterUrl, PHP_URL_PATH))->assertOk()->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    // replacing deletes the old file and changes the URL
    $this->actingAs($admin)->post($url, ['poster' => UploadedFile::fake()->image('boxing2.png', 800, 1000)]);
    Storage::assertMissing($first);
    expect($s->event->fresh()->posterUrl())->not->toBe($posterUrl);

    $this->actingAs(Scenario::userWithRole('Gate Scanner'))->delete($url)->assertForbidden();
    $this->actingAs($admin)->delete($url)->assertSessionHas('success');
    expect($s->event->fresh()->poster_path)->toBeNull();
    $this->get("/e/{$s->event->slug}/poster")->assertNotFound();
});
