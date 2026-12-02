<?php

use App\Models\CheckinEvent;
use App\Models\Event;
use App\Models\Ticket;
use App\Models\TicketAdmission;
use App\Services\Credentials\KeyStore;
use App\Services\Sync\BundleCipher;
use App\Services\Sync\SyncBundle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

// Remove bundle files written by these tests.
afterEach(function () {
    foreach (glob(storage_path('app/private/sync/{test,upload,export,api-export,api-import}-*.{jsonl.gz,kems}'), GLOB_BRACE) as $f) {
        @unlink($f);
    }
});

function bundleFile(Event $event, ?string $since = null): string
{
    return app(SyncBundle::class)->exportToFile($event, $since, SyncBundle::tempPath('test'))['path'];
}

function bundleText(string $path): string
{
    $plain = SyncBundle::tempPath('test');
    BundleCipher::decryptFile($path, $plain, config('ems.sync.secret'));
    $text = gzdecode(file_get_contents($plain));
    @unlink($plain);

    return $text;
}

it('round-trips an event without duplicates and keeps personal data encrypted', function () {
    $s = Scenario::make();
    $ticket = $s->ticket(attendee: ['phone' => '09171112222']);
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $scan = $phone->scan(['event_id' => $s->event->id, 'ticket_id' => $ticket->id, 'result_code' => 'VALID', 'scanned_gate_id' => $s->g3->id]);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$scan]])->assertOk();

    $file = bundleFile($s->event);
    expect(bundleText($file))->not->toContain('9171112222')->not->toContain('PRIVATE KEY');

    // Simulate a fresh server: wipe and import.
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    foreach (['checkin_events', 'ticket_admissions', 'tickets', 'attendees', 'registrations', 'ticket_status_changes'] as $t) {
        DB::table($t)->delete();
    }
    DB::statement('SET FOREIGN_KEY_CHECKS=1');

    $result = app(SyncBundle::class)->importFile($file);
    expect($result['event_id'])->toBe($s->event->id)
        ->and($result['counts']['tickets'])->toBe(1)->and($result['counts']['checkin_events'])->toBe(1)
        ->and(Ticket::find($ticket->id)->attendee->phone)->toBe('+639171112222')
        ->and(CheckinEvent::find($scan['id'])->device_id)->toBe($phone->deviceId)
        ->and(TicketAdmission::find($ticket->id)->state)->toBe('inside');

    // Importing the same bundle again changes nothing.
    $again = app(SyncBundle::class)->importFile($file);
    expect(array_sum($again['counts']))->toBe(0)->and(CheckinEvent::count())->toBe(1);
});

it('streams large tables in chunks', function () {
    $s = Scenario::make();
    foreach (range(1, 2500) as $i) {
        DB::table('audit_logs')->insert(['id' => strtolower((string) Str::ulid()), 'event_id' => $s->event->id, 'action' => 'test.bulk',
            'origin' => 'cloud', 'created_at' => now()]);
    }
    $lines = array_filter(explode("\n", bundleText(bundleFile($s->event))));
    $auditLines = array_filter($lines, fn ($l) => str_starts_with($l, '{"t":"audit_logs"'));

    expect(count($auditLines))->toBe(3) // 1000 + 1000 + 500
        ->and(json_decode(end($lines), true)['end']['counts']['audit_logs'])->toBe(2500);
});

it('uses last-writer-wins for mutable rows', function () {
    $s = Scenario::make();
    $file = bundleFile($s->event);
    $s->event->update(['name' => 'Renamed locally']); // newer row_version locally

    app(SyncBundle::class)->importFile($file);
    expect($s->event->fresh()->name)->toBe('Renamed locally');
});

it('refuses a tampered or truncated bundle before writing anything', function () {
    $s = Scenario::make();
    $file = bundleFile($s->event);
    $text = bundleText($file);

    file_put_contents($file, gzencode(str_replace($s->event->name, 'Hacked', $text)));
    expect(fn () => app(SyncBundle::class)->importFile($file))->toThrow(RuntimeException::class, 'mismatch');

    $lines = explode("\n", trim($text));
    array_pop($lines); // drop the signed "end" line
    file_put_contents($file, gzencode(implode("\n", $lines)."\n"));
    expect(fn () => app(SyncBundle::class)->importFile($file))->toThrow(RuntimeException::class, 'mismatch');
    expect($s->event->fresh()->name)->not->toBe('Hacked');
});

it('serves the sync API only to callers holding the shared secret', function () {
    $s = Scenario::make();
    $this->getJson("/api/sync/v1/events/{$s->event->id}/export")->assertStatus(401);

    $ts = (string) time();
    $path = "/api/sync/v1/events/{$s->event->id}/export";
    $res = $this->withHeaders(['X-Sync-Timestamp' => $ts, 'X-Sync-Signature' => SyncBundle::sign('GET', $path, $ts, '')])->get($path)->assertOk();
    $copy = SyncBundle::tempPath('test');
    file_put_contents($copy, $res->streamedContent() ?: file_get_contents($res->baseResponse->getFile()->getPathname()));
    $body = bundleText($copy);
    expect(json_decode(strtok($body, "\n"), true)['manifest']['event_id'])->toBe($s->event->id);
});

it('accepts a pushed bundle over the sync API', function () {
    $s = Scenario::make();
    $file = bundleFile($s->event);
    $s->event->update(['name' => 'Older local name', 'row_version' => 0, 'updated_at' => now()->subDay()]);

    $ts = (string) time();
    $path = "/api/sync/v1/events/{$s->event->id}/import";
    $body = file_get_contents($file);
    $this->call('POST', $path, [], [], [], [
        'HTTP_X_SYNC_TIMESTAMP' => $ts, 'HTTP_X_SYNC_SIGNATURE' => SyncBundle::sign('POST', $path, $ts, $body),
        'CONTENT_TYPE' => 'application/gzip', 'HTTP_ACCEPT' => 'application/json',
    ], $body)->assertOk()->assertJson(['status' => 'ok']);
});

it('downloads and imports bundles from the admin Sync page', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $res = $this->actingAs($admin)->get("/config/sync/export/{$s->event->id}")->assertOk();
    $download = $res->baseResponse->getFile()->getPathname();
    $copy = SyncBundle::tempPath('upload');
    copy($download, $copy);

    $this->actingAs($admin)->post('/config/sync/import', ['file' => new UploadedFile($copy, 'bundle.jsonl.gz', 'application/gzip', null, true)])
        ->assertSessionHas('success');
});

it('refuses to import over a locally created staff account with the same email', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $file = bundleFile($s->event);
    DB::table('users')->where('id', $admin->id)->update(['id' => strtolower((string) Str::ulid())]);
    app(SyncBundle::class)->importFile($file);
})->throws(RuntimeException::class, 'conflict');

it('gives on-site servers key ids that cannot collide with the cloud', function () {
    config(['ems.origin' => 'onsite-main', 'ems.keys_path' => storage_path('framework/testing/keys-onsite-'.getmypid())]);
    $key = app(KeyStore::class)->generate('walkin');
    expect($key->kid)->toBeGreaterThanOrEqual(128);
});

it('encrypts bundle files so they cannot be read or altered without the sync secret', function () {
    $s = Scenario::make();
    $s->ticket();
    $file = bundleFile($s->event);
    $raw = file_get_contents($file);

    expect(BundleCipher::isEncrypted($file))->toBeTrue()
        ->and(@gzdecode($raw))->toBeFalse()
        ->and(bundleText($file))->toContain('"t":"tickets"');

    // A server with another secret cannot open it.
    config(['ems.sync.secret' => 'another-secret']);
    expect(fn () => app(SyncBundle::class)->importFile($file))->toThrow(RuntimeException::class, 'decrypt');
});

it('refuses a tampered or truncated encrypted bundle', function () {
    $s = Scenario::make();
    $s->ticket();
    $file = bundleFile($s->event);
    $raw = file_get_contents($file);

    $flipped = $raw;
    $flipped[strlen($raw) - 5] = chr(ord($flipped[strlen($raw) - 5]) ^ 1);
    file_put_contents($file, $flipped);
    expect(fn () => app(SyncBundle::class)->importFile($file))->toThrow(RuntimeException::class, 'decrypt');

    file_put_contents($file, substr($raw, 0, intdiv(strlen($raw), 2)));
    expect(fn () => app(SyncBundle::class)->importFile($file))->toThrow(RuntimeException::class, 'decrypt');
});
