<?php

use Illuminate\Support\Facades\DB;

it('runs the test suite against MySQL, like production', function () {
    expect(DB::connection()->getDriverName())->toBe('mysql');
});

it('stores time in UTC and displays it in Manila time', function () {
    expect(config('app.timezone'))->toBe('UTC')
        ->and(config('ems.display_timezone'))->toBe('Asia/Manila');
});

it('declares a valid server origin', function () {
    expect(config('ems.origin'))->toBeIn(['cloud', 'onsite-main', 'onsite-backup']);
});

it('has the sodium extension needed for Ed25519 ticket signatures', function () {
    expect(function_exists('sodium_crypto_sign_detached'))->toBeTrue();
});

it('answers the health check', function () {
    $this->get('/up')->assertOk();
});
