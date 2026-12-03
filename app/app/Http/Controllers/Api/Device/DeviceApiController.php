<?php

namespace App\Http\Controllers\Api\Device;

use App\Actions\Checkins\IngestCheckins;
use App\Exceptions\EnrollmentFailed;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\ScannerDevice;
use App\Models\SigningKey;
use App\Services\Devices\ConfigBundleBuilder;
use App\Services\Devices\DeviceManager;
use App\Services\Devices\RequestSignature;
use App\Services\Devices\TicketFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** JSON API used by the scanner PWA. See docs/device-api.md. */
class DeviceApiController extends Controller
{
    public function enroll(Request $request, DeviceManager $devices, ConfigBundleBuilder $bundles): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'device_uuid' => ['required', 'string', 'min:16', 'max:64'],
            'name' => ['nullable', 'string', 'max:100'],
            'platform' => ['nullable', 'string', 'max:120'],
            'user_agent' => ['nullable', 'string', 'max:500'],
            'app_version' => ['nullable', 'string', 'max:30'],
            // Required: every device API call is then signed, so a copied token alone is useless.
            'public_key' => ['required', 'string', 'max:500', function ($attr, $value, $fail) {
                if (! is_string($value) || ! RequestSignature::isValidPublicKey($value)) { // 'string' fails apart for a list
                    $fail('The device public key must be an ECDSA P-256 key (SPKI, base64).');
                }
            }],
        ]);

        try {
            [$device, $token] = $devices->enroll($data['code'], $data, $request->ip());
        } catch (EnrollmentFailed $e) {
            return response()->json(['code' => 'ENROLLMENT_FAILED', 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'device_id' => $device->id,
            'token' => $token,
            'config' => $config = $bundles->build($device),
            // Trust anchor for verifying future config bundles (TOFU over the staff LAN).
            'bundle_public_key' => SigningKey::where('kid', $config['kid'])->value('public_key'),
        ], 201);
    }

    public function config(Request $request, ConfigBundleBuilder $bundles): JsonResponse
    {
        return response()->json($bundles->build($this->device($request)));
    }

    public function tickets(Request $request, TicketFeed $feed): JsonResponse
    {
        $limit = min((int) $request->query('limit', config('ems.devices.ticket_page_size')), 50000);

        return response()->json($feed->page($this->event($request), $request->query('after'), max($limit, 1)));
    }

    public function ticketChanges(Request $request, TicketFeed $feed): JsonResponse
    {
        return response()->json($feed->changes($this->event($request), (int) $request->query('since', 0)));
    }

    public function admissions(Request $request, TicketFeed $feed): JsonResponse
    {
        return response()->json($feed->admissions($this->event($request), $request->query('since')));
    }

    public function checkins(Request $request, IngestCheckins $ingest): JsonResponse
    {
        $request->validate(['events' => ['required', 'array', 'max:1000']]);

        return response()->json($ingest->handle($this->device($request), $request->input('events')));
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'battery_level' => ['nullable', 'integer', 'between:0,100'],
            'battery_charging' => ['nullable', 'boolean'],
            'pending_queue_count' => ['nullable', 'integer', 'min:0'],
            'config_version' => ['nullable', 'integer', 'min:0'],
            'ticket_delta_seq' => ['nullable', 'integer', 'min:0'],
            'local_ticket_count' => ['nullable', 'integer', 'min:0'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'platform' => ['nullable', 'string', 'max:120'],
            'force_sync_done' => ['nullable', 'boolean'],
        ]);
        $device = $this->device($request);
        $assignment = $device->currentAssignment;
        $event = $assignment ? Event::find($assignment->event_id) : null;
        $lease = now()->addHours($event?->device_lease_hours ?? 12);

        $device->forceFill(array_filter([
            'battery_level' => $data['battery_level'] ?? null,
            'battery_charging' => $data['battery_charging'] ?? null,
            'pending_queue_count' => $data['pending_queue_count'] ?? 0,
            'config_version' => $data['config_version'] ?? null,
            'ticket_delta_seq' => $data['ticket_delta_seq'] ?? null,
            'local_ticket_count' => $data['local_ticket_count'] ?? null,
            'app_version' => $data['app_version'] ?? null,
            'platform' => $data['platform'] ?? null,
            'lease_expires_at' => $lease,
        ], fn ($v) => $v !== null));
        if (! empty($data['force_sync_done'])) {
            $device->force_sync_requested_at = null;
            $device->last_sync_at = now();
        }
        $device->saveQuietly();

        return response()->json([
            'server_time_ms' => (int) floor(microtime(true) * 1000),
            'config_version' => $event?->config_version,
            'gate_id' => $assignment?->gate_id,
            'event_id' => $assignment?->event_id,
            'force_sync' => $device->force_sync_requested_at !== null,
            // Asked for by an admin, or the key expires soon: phones in use never reach the expiry date.
            'rotate_credential' => $device->rotation_requested_at !== null
                || $request->attributes->get('device_credential')->expires_at->lt(now()->addDays(config('ems.devices.renew_before_days'))),
            'lease_expires_at' => $lease->toIso8601String(),
        ]);
    }

    public function rotate(Request $request, DeviceManager $devices): JsonResponse
    {
        [$token] = $devices->rotate($this->device($request), $request->attributes->get('device_credential'));

        return response()->json(['token' => $token]);
    }

    private function device(Request $request): ScannerDevice
    {
        return $request->attributes->get('device');
    }

    private function event(Request $request): Event
    {
        $assignment = $this->device($request)->currentAssignment;
        abort_unless($assignment, 409, 'This device is not assigned to an event.');

        return Event::findOrFail($assignment->event_id);
    }
}
