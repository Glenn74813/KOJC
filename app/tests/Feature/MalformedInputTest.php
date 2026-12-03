<?php

use Tests\Support\FakePhone;
use Tests\Support\Scenario;

/*
 * Hostile input must never crash the server (HTTP 500). Every field of each public form and device API call is
 * replaced in turn by values of the wrong type or size; the answer must be a refusal (4xx) or a normal response.
 * Added after VAPT 2026-12-03 (N1: a phone sent as a list crashed registration).
 */

/** Values of the wrong type or size, put in place of each field in turn. */
function hostileValues(): array
{
    return [
        'list' => ['a', 'b'],
        'object' => ['x' => ['y' => 1]],
        'deep list' => [[[['z']]]],
        'null' => null,
        'true' => true,
        'number' => 12345,
        'float' => 1.5e308,
        'empty' => '',
        'huge' => str_repeat('A', 20000),
        'unicode' => "\u{202E}\u{0000}😀<script>",
        'sql-ish' => "' OR 1=1 --",
    ];
}

/** Every dot path of a payload (leaves and branches), e.g. leader, leader.phone, members.0.first_name. */
function payloadPaths(array $data, string $prefix = ''): array
{
    $paths = [];
    foreach ($data as $k => $v) {
        $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
        $paths[] = $path;
        if (is_array($v)) {
            $paths = [...$paths, ...payloadPaths($v, $path)];
        }
    }

    return $paths;
}

/** @return iterable<string, array> the valid payload with one field replaced, for every field and hostile value */
function mutations(array $valid): iterable
{
    foreach (payloadPaths($valid) as $path) {
        foreach (hostileValues() as $name => $value) {
            $copy = $valid;
            data_set($copy, $path, $value);
            yield "{$path} = {$name}" => $copy;
        }
    }
}

function assertNoCrash($response, string $case): void
{
    expect($response->status())->toBeLessThan(500, "Server error for {$case}: ".substr((string) $response->getContent(), 0, 300));
}

it('never crashes the public registration form', function () {
    $s = Scenario::make();
    $valid = [
        'seat_group_id' => $s->ga->id,
        'leader' => ['first_name' => 'Ana', 'last_name' => 'Reyes', 'phone' => '09171234567', 'email' => 'ana@example.com', 'custom' => ['church' => 'Davao']],
        'members' => [['first_name' => 'Ben', 'last_name' => 'Reyes', 'phone' => '09170000001']],
        'consent' => true,
        'website' => '',
    ];
    config(['ems.limits.registration_per_ip' => 100000, 'ems.limits.registration_per_phone' => 100000]);
    foreach (mutations($valid) as $case => $payload) {
        assertNoCrash($this->postJson("/e/{$s->event->slug}", $payload), $case);
    }
});

it('never crashes the resend form or the login form', function () {
    $s = Scenario::make();
    config(['ems.limits.resend_per_ip' => 100000, 'ems.limits.resend_per_contact' => 100000]);
    foreach (mutations(['contact' => '09171234567']) as $case => $payload) {
        assertNoCrash($this->postJson("/e/{$s->event->slug}/resend", $payload), "resend {$case}");
    }
    foreach (mutations(['email' => 'nobody@example.com', 'password' => 'wrong-password', 'remember' => false]) as $case => $payload) {
        RateLimiter::clear('nobody@example.com|127.0.0.1');
        assertNoCrash($this->postJson('/login', $payload), "login {$case}");
    }
});

it('never crashes device enrollment', function () {
    foreach (mutations(['code' => 'AAAA-BBBB-CCCC', 'device_uuid' => '00000000-0000-4000-8000-000000000000', 'name' => 'Phone', 'platform' => 'Android', 'public_key' => 'x']) as $case => $payload) {
        RateLimiter::clear(md5('device-enroll127.0.0.1'));
        assertNoCrash($this->postJson('/api/device/v1/enroll', $payload), "enroll {$case}");
    }
});

it('never crashes the device check-in upload or heartbeat', function () {
    config(['ems.limits.device_api_per_key' => 100000, 'ems.limits.device_api_per_ip' => 100000]);
    $s = Scenario::make();
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $scan = $phone->scan(['event_id' => $s->event->id, 'ticket_id' => $ticket->id, 'result_code' => 'VALID', 'scanned_gate_id' => $s->g3->id,
        'override_by' => null, 'override_reason' => null, 'seat_group_id' => $ticket->seat_group_id, 'config_version' => 1]);
    foreach (mutations(['events' => [$scan]]) as $case => $payload) {
        if (is_array($payload['events'] ?? null) && is_array($payload['events'][0] ?? null) && ! str_starts_with($case, 'events.0.id')) {
            $payload['events'][0]['id'] = strtolower((string) Str::ulid()); // fresh, so nothing is skipped as a repeat
        }
        assertNoCrash($phone->call('POST', '/api/device/v1/checkins', $payload), "checkins {$case}");
    }
    foreach (mutations(['battery_level' => 50, 'battery_charging' => true, 'pending_queue_count' => 0, 'config_version' => 1, 'app_version' => '1.0', 'force_sync_done' => false]) as $case => $payload) {
        assertNoCrash($phone->call('POST', '/api/device/v1/heartbeat', $payload), "heartbeat {$case}");
    }
});
