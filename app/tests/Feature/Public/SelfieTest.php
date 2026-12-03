<?php

use App\Actions\Setup\FormTemplateApplier;
use App\Models\AuditLog;
use App\Models\FormTemplate;
use App\Models\Registration;
use App\Services\Sync\SyncBundle;
use App\Support\Selfie;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Scenario;

$person = ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => '09171234567'];

/** A real JPEG with a GPS tag-like comment, so we can check the stored copy is re-drawn. */
function selfieUpload(int $w = 1200, int $h = 1600): UploadedFile
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 150, 120));
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = ob_get_clean();
    $path = tempnam(sys_get_temp_dir(), 'selfie');
    file_put_contents($path, $jpeg."\xFF\xFEsecret-gps-note");

    return new UploadedFile($path, 'selfie.jpg', 'image/jpeg', null, true);
}

beforeEach(fn () => Storage::fake('local'));

it('lets the admin switch the selfie on and off on the event form', function () {
    $s = Scenario::make();
    $this->actingAs(Scenario::admin())->put("/events/{$s->event->id}/form/{$s->form->id}", [
        'name' => 'Registration', 'status' => 'active', 'requires_approval' => false, 'waitlist_enabled' => true,
        'email_required' => false, 'selfie_required' => true, 'max_group_size' => 10,
        'consent_text' => 'We keep your data safe.', 'consent_version' => '1',
    ])->assertSessionHasNoErrors();

    expect($s->form->fresh()->selfie_required)->toBeTrue();
    $this->get("/e/{$s->event->slug}")->assertInertia(fn ($p) => $p->where('form.selfie_required', true));
});

it('requires the selfie when it is on, and stores it encrypted and resized', function () use ($person) {
    $s = Scenario::make();
    $s->form->update(['selfie_required' => true]);

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true])->assertSessionHasErrors('selfie');
    expect(Registration::count())->toBe(0);

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'selfie' => selfieUpload()])->assertSessionHasNoErrors();
    $leader = Registration::first()->leader;
    expect($leader->selfie_path)->not->toBeNull();

    $stored = Storage::disk('local')->get($leader->selfie_path);
    expect($stored)->not->toContain("\xFF\xD8")->not->toContain('secret-gps-note'); // encrypted at rest
    $jpeg = Selfie::read($leader);
    [$w, $h] = getimagesizefromstring($jpeg);
    expect([$w, $h])->toBe([600, 800])->and($jpeg)->not->toContain('secret-gps-note'); // resized, extra data dropped
});

it('does not ask for a selfie when it is off', function () use ($person) {
    $s = Scenario::make();
    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true])->assertSessionHasNoErrors();
    expect(Registration::first()->leader->selfie_path)->toBeNull();
});

it('refuses a file that is not a photo', function () use ($person) {
    $s = Scenario::make();
    $s->form->update(['selfie_required' => true]);
    $fake = UploadedFile::fake()->createWithContent('selfie.jpg', 'not an image');

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'selfie' => $fake])->assertSessionHasErrors('selfie');
    expect(Registration::count())->toBe(0);
});

it('shows the selfie only to staff who may see personal details, and audits each view', function () use ($person) {
    $s = Scenario::make();
    $s->form->update(['selfie_required' => true]);
    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'selfie' => selfieUpload()]);
    $reg = Registration::first();
    $url = "/events/{$s->event->id}/attendees/{$reg->leader_attendee_id}/selfie";

    $this->actingAs(Scenario::userWithRole('Gate Supervisor'))->get($url)->assertForbidden();
    $r = $this->actingAs(Scenario::admin())->get("/events/{$s->event->id}/registrations/{$reg->id}");
    $r->assertInertia(fn ($p) => $p->where('attendees.0.selfie_url', url($url)));
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('Cache-Control', 'no-store, private');
    expect(AuditLog::where('action', 'pii.selfie_viewed')->count())->toBe(1);
});

it('copies the selfie setting from a form template', function () {
    $s = Scenario::make();
    $template = FormTemplate::create(['name' => 'With selfie', 'consent_text' => 'x', 'selfie_required' => true]);
    app(FormTemplateApplier::class)->apply($s->event, $template);

    expect($s->form->fresh()->selfie_required)->toBeTrue();
});

it('refuses a huge picture before decoding it', function () use ($person) {
    $s = Scenario::make();
    $s->form->update(['selfie_required' => true]);
    $img = imagecreate(9000, 9000); // ~81 megapixels, but a tiny file
    imagecolorallocate($img, 255, 255, 255);
    $path = tempnam(sys_get_temp_dir(), 'big');
    imagepng($img, $path, 9);

    $this->post("/e/{$s->event->slug}", ['leader' => $person, 'consent' => true, 'selfie' => new UploadedFile($path, 'big.png', 'image/png', null, true)])
        ->assertSessionHasErrors(['selfie' => 'The photo is too large. Please take the selfie again with the phone camera.']);
    expect(Registration::count())->toBe(0);
});

it('keeps selfies out of sync bundles (the photo stays on the server that took it)', function () {
    $ref = new ReflectionClassConstant(SyncBundle::class, 'EXCLUDE_COLUMNS');
    expect($ref->getValue()['attendees'])->toContain('selfie_path');
});
