<?php

use App\Http\Controllers\Api\Device\DeviceApiController;
use App\Http\Controllers\Api\SyncApiController;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\GzipJson;
use App\Http\Middleware\VerifySyncSignature;
use Illuminate\Support\Facades\Route;

// Scanner PWA API (served by the on-site server on event day).
Route::prefix('device/v1')->group(function () {
    Route::post('enroll', [DeviceApiController::class, 'enroll'])->middleware('throttle:device-enroll');

    Route::middleware([AuthenticateDevice::class, 'throttle:device-api'])->group(function () {
        Route::get('config', [DeviceApiController::class, 'config']);
        Route::get('tickets', [DeviceApiController::class, 'tickets'])->middleware(GzipJson::class);
        Route::get('ticket-changes', [DeviceApiController::class, 'ticketChanges'])->middleware(GzipJson::class);
        Route::get('admissions', [DeviceApiController::class, 'admissions'])->middleware(GzipJson::class);
        Route::post('checkins', [DeviceApiController::class, 'checkins']);
        Route::post('heartbeat', [DeviceApiController::class, 'heartbeat']);
        Route::post('credential/rotate', [DeviceApiController::class, 'rotate']);
    });
});

// Server-to-server sync (on-site <-> cloud), HMAC-signed with EMS_SYNC_SECRET.
Route::prefix('sync/v1')->middleware(VerifySyncSignature::class)->group(function () {
    Route::get('events/{event}/export', [SyncApiController::class, 'export']);
    Route::post('events/{event}/import', [SyncApiController::class, 'import']);
});
