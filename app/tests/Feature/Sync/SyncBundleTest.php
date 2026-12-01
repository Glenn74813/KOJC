<?php

use App\Models\CheckinEvent;
use App\Models\Ticket;
use App\Models\TicketAdmission;
use App\Services\Credentials\KeyStore;
use App\Services\Sync\SyncBundle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

it('round-trips an event without duplicates and keeps personal data encrypted', function () {
    $s = Scenario::make();
    $ticket = $s->ticket(attendee: ['phone' => '09171112222']);
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $scan = $phone->scan(['event_id' => $s->event->id, 'ticket_id' => $ticket->id, 'result_code' => 'VALID', 'scanned_gate_id' => $s->g3->id]);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$scan]])->assertOk();

    $bundle = app(SyncBundle::class)->export($s->event);
    expect(json_encode($bundle))->not->toContain('9171112222')
        ->and(json_encode($bundle))->not->toContain('PRIVATE KEY');

    // Simulate a fresh server: wipe and import.
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    foreach (['checkin_events', 'ticket_admissions', 'tickets', 'attendees', 'registrations', 'ticket_status_changes'] as $t) {
        DB::table($t)->delete();
    }
    DB::statement('SET FOREIGN_KEY_CHECKS=1');

    $counts = app(SyncBundle::class)->import($bundle);
    expect($counts['tickets'])->toBe(1)->and($counts['checkin_events'])->toBe(1)
        ->and(Ticket::find($ticket->id)->attendee->phone)->toBe('+639171112222')
        ->and(CheckinEvent::find($scan['id'])->device_id)->toBe($phone->deviceId)
        ->and(TicketAdmission::find($ticket->id)->state)->toBe('inside');

    // Importing the same bundle again changes nothing.
    $again = app(SyncBundle::class)->import($bundle);
    expect(array_sum($again))->toBe(0)->and(CheckinEvent::count())->toBe(1);
});

it('uses last-writer-wins for mutable rows', function () {
    $s = Scenario::make();
    $bundle = app(SyncBundle::class)->export($s->event);
    $s->event->update(['name' => 'Renamed locally']); // newer row_version locally

    app(SyncBundle::class)->import($bundle);
    expect($s->event->fresh()->name)->toBe('Renamed locally');
});

it('refuses a tampered bundle', function () {
    $s = Scenario::make();
    $bundle = app(SyncBundle::class)->export($s->event);
    $bundle['data']['tables']['events'][0]['name'] = 'Hacked';
    app(SyncBundle::class)->import($bundle);
})->throws(RuntimeException::class, 'mismatch');

it('serves the sync API only to callers holding the shared secret', function () {
    $s = Scenario::make();
    $this->getJson("/api/sync/v1/events/{$s->event->id}/export")->assertStatus(401);

    $ts = (string) time();
    $path = "/api/sync/v1/events/{$s->event->id}/export";
    $this->withHeaders(['X-Sync-Timestamp' => $ts, 'X-Sync-Signature' => SyncBundle::sign('GET', $path, $ts, '')])
        ->getJson($path)->assertOk()->assertJsonPath('manifest.event_id', $s->event->id);
});

it('refuses to import over a locally created staff account with the same email', function () {
    $s = Scenario::make();
    $admin = Scenario::admin();
    $bundle = app(SyncBundle::class)->export($s->event);
    DB::table('users')->where('id', $admin->id)->update(['id' => strtolower((string) Str::ulid())]);
    app(SyncBundle::class)->import($bundle);
})->throws(RuntimeException::class, 'conflict');

it('gives on-site servers key ids that cannot collide with the cloud', function () {
    config(['ems.origin' => 'onsite-main', 'ems.keys_path' => storage_path('framework/testing/keys-onsite-'.getmypid())]);
    $key = app(KeyStore::class)->generate('walkin');
    expect($key->kid)->toBeGreaterThanOrEqual(128);
});
