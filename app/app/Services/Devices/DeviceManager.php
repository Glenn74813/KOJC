<?php

namespace App\Services\Devices;

use App\Exceptions\EnrollmentFailed;
use App\Models\DeviceCredential;
use App\Models\DeviceEnrollmentToken;
use App\Models\DeviceStatusHistory;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\ScannerDevice;
use App\Models\ScannerDeviceAssignment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Codes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phone/tablet lifecycle: enrollment invitations, single-use pairing codes,
 * device-specific credentials, assignment, rotation and revocation.
 */
class DeviceManager
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * @return array{0: DeviceEnrollmentToken, 1: string} token + pairing code shown ONCE (e.g. "AB12-CD34-EF56")
     */
    public function createInvitation(
        ?Event $event, ?EventGate $gate, ?User $staff, string $deviceType = 'scanner', ?string $label = null, ?int $ttlMinutes = null,
    ): array {
        do {
            $lookup = Codes::random(4);
        } while (DeviceEnrollmentToken::where('lookup', $lookup)->exists());
        $secret = Codes::random(8);

        $token = DeviceEnrollmentToken::create([
            'event_id' => $event?->id,
            'gate_id' => $event ? $gate?->id : null,
            'intended_staff_user_id' => $staff?->id,
            'device_type' => $deviceType,
            'lookup' => $lookup,
            'token_hash' => hash('sha256', $secret),
            'label' => $label,
            'expires_at' => now()->addMinutes($ttlMinutes ?? config('ems.devices.enrollment_ttl_minutes')),
            'created_by' => auth()->id(),
        ]);
        $this->audit->log('device.invitation_created', $token, [], ['gate_id' => $gate?->id, 'expires_at' => $token->expires_at], null, $event?->id);

        $code = $lookup.$secret;

        return [$token, substr($code, 0, 4).'-'.substr($code, 4, 4).'-'.substr($code, 8, 4)];
    }

    public function revokeInvitation(DeviceEnrollmentToken $token): void
    {
        $token->update(['revoked_at' => now()]);
        $this->audit->log('device.invitation_revoked', $token);
    }

    /**
     * @param  array{device_uuid: string, name?: string, platform?: string, user_agent?: string, app_version?: string, public_key?: string}  $info
     * @return array{0: ScannerDevice, 1: string, 2: DeviceCredential} device, bearer token (shown once), credential
     */
    public function enroll(string $code, array $info, ?string $ip = null): array
    {
        $code = Codes::normalize($code);
        if (strlen($code) !== 12) {
            $this->failed(null, 'malformed code');
        }
        $lookup = substr($code, 0, 4);
        $secret = substr($code, 4);

        // Failures are returned (not thrown) from the transaction so the
        // failed-attempt counter and audit entry are committed.
        $result = DB::transaction(function () use ($lookup, $secret, $info) {
            $token = DeviceEnrollmentToken::where('lookup', $lookup)->lockForUpdate()->first();
            if (! $token) {
                return [null, 'unknown code'];
            }
            if (! $token->isUsable()) {
                return [$token, 'code '.$token->state()];
            }
            if (! hash_equals($token->token_hash, hash('sha256', $secret))) {
                $token->increment('failed_attempts');
                if ($token->failed_attempts >= config('ems.devices.enrollment_max_failures')) {
                    $token->update(['revoked_at' => now()]);
                }

                return [$token, 'wrong secret'];
            }

            $device = ScannerDevice::firstOrNew(['device_uuid' => $info['device_uuid']]);
            $wasStatus = $device->exists ? $device->status : null;
            $event = $token->event;
            $device->fill([
                'device_type' => $token->device_type,
                'name' => $info['name'] ?? $token->label ?? $device->name ?? 'Scanner '.substr($info['device_uuid'], 0, 6),
                'platform' => $info['platform'] ?? null,
                'user_agent' => isset($info['user_agent']) ? substr($info['user_agent'], 0, 255) : null,
                'app_version' => $info['app_version'] ?? null,
                'public_key' => $info['public_key'] ?? null,
                'status' => 'active',
                'enrolled_at' => now(),
                'lease_expires_at' => now()->addHours($event?->device_lease_hours ?? 12),
                'force_sync_requested_at' => null,
                'rotation_requested_at' => null,
                'config_version' => null,
                'ticket_delta_seq' => null,
            ])->save();

            // Re-enrollment invalidates everything issued before.
            DeviceCredential::where('device_id', $device->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoke_reason' => 're-enrolled']);

            if ($event) {
                $this->assignInternal($device, $event, $token->gate, $token->intended_staff_user_id);
            } else {
                // Enrolled ahead of the event: the phone waits until an admin assigns it.
                ScannerDeviceAssignment::where('device_id', $device->id)->where('status', 'active')
                    ->update(['status' => 'ended', 'effective_until' => now()]);
                $device->unsetRelation('currentAssignment');
            }
            [$plain, $credential] = $this->issueCredential($device, $event?->id, $event ? $token->gate_id : null);

            $token->update(['used_at' => now(), 'used_by_device_id' => $device->id]);
            $this->history($device, $wasStatus, 'active', $wasStatus ? 're-enrolled' : 'enrolled');
            $this->audit->log($wasStatus ? 'device.re_enrolled' : 'device.enrolled', $device, [], [
                'event_id' => $event?->id, 'gate_id' => $token->gate_id, 'invitation_id' => $token->id,
            ], null, $event?->id, $device->id, $token->created_by);

            return [$device->refresh(), $plain, $credential];
        });

        if (count($result) === 2) {
            $this->failed(...$result);
        }

        return $result;
    }

    /** Device-initiated rotation: new credential, old one revoked. */
    public function rotate(ScannerDevice $device, DeviceCredential $current): array
    {
        return DB::transaction(function () use ($device, $current) {
            // The old credential stays valid until the phone first uses the new one (AuthenticateDevice revokes it
            // then): if this response is lost on bad Wi-Fi, the phone keeps working and simply asks again. A new
            // credential from an earlier, lost answer is never used, so it is withdrawn now.
            DeviceCredential::where('rotated_from_id', $current->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoke_reason' => 'rotation retried']);
            [$plain, $credential] = $this->issueCredential($device, $current->event_id, $current->gate_id, $current->id);
            // rotation_requested_at and renewal_allowed_until stay: if this answer is lost, the phone (still on its old
            // key) asks again. Both are cleared when the phone first uses the new key (AuthenticateDevice).
            $this->audit->log('device.credential_rotated', $device, [], ['credential_id' => $credential->id], null, $current->event_id, $device->id);

            return [$plain, $credential];
        });
    }

    /** suspended | revoked | lost | active */
    public function setStatus(ScannerDevice $device, string $status, ?string $reason = null): void
    {
        DB::transaction(function () use ($device, $status, $reason) {
            $from = $device->status;
            if ($status === 'active' && in_array($from, ['revoked', 'lost'], true)) {
                throw new \InvalidArgumentException('Revoked or lost devices must be re-enrolled.');
            }
            $device->update(['status' => $status]);
            if (in_array($status, ['revoked', 'lost'], true)) {
                DeviceCredential::where('device_id', $device->id)->whereNull('revoked_at')
                    ->update(['revoked_at' => now(), 'revoke_reason' => $status]);
                ScannerDeviceAssignment::where('device_id', $device->id)->where('status', 'active')
                    ->update(['status' => 'ended', 'effective_until' => now()]);
                $device->update(['lease_expires_at' => now()]);
            }
            $this->history($device, $from, $status, $reason);
            $this->audit->log("device.{$status}", $device, ['status' => $from], ['status' => $status], $reason, null, $device->id);
        });
    }

    public function assign(ScannerDevice $device, Event $event, ?EventGate $gate, ?string $staffUserId, ?string $reason = null): ScannerDeviceAssignment
    {
        return DB::transaction(function () use ($device, $event, $gate, $staffUserId, $reason) {
            $old = $device->currentAssignment;
            $assignment = $this->assignInternal($device, $event, $gate, $staffUserId);
            DeviceCredential::where('device_id', $device->id)->whereNull('revoked_at')
                ->update(['event_id' => $event->id, 'gate_id' => $gate?->id]);
            $this->audit->log('device.reassigned', $device,
                ['event_id' => $old?->event_id, 'gate_id' => $old?->gate_id, 'staff_user_id' => $old?->staff_user_id],
                ['event_id' => $event->id, 'gate_id' => $gate?->id, 'staff_user_id' => $staffUserId],
                $reason, $event->id, $device->id);

            return $assignment;
        });
    }

    public function requestForceSync(ScannerDevice $device): void
    {
        $device->update(['force_sync_requested_at' => now()]);
        $this->audit->log('device.force_sync_requested', $device, [], [], null, null, $device->id);
    }

    /** "Rotate key": a working phone swaps its key for a new one the next time it connects. */
    public function requestRotation(ScannerDevice $device): void
    {
        $this->refuseIfGone($device);
        $device->update(['rotation_requested_at' => now()]);
        $this->audit->log('device.rotation_requested', $device, [], [], null, null, $device->id);
    }

    /**
     * "Renew expired key": a phone whose key has expired may get a new one with its old key and signing key the
     * next time it connects, so the same device keeps working without a new pairing code.
     */
    public function allowRenewal(ScannerDevice $device): void
    {
        $this->refuseIfGone($device);
        $until = now()->addDays(config('ems.devices.renewal_window_days'));
        // The phone asks by itself once its key is refused as expired; this only opens the window.
        $device->update(['renewal_allowed_until' => $until]);
        $this->audit->log('device.renewal_allowed', $device, [], ['renewal_allowed_until' => $until], null, null, $device->id);
    }

    private function refuseIfGone(ScannerDevice $device): void
    {
        if (in_array($device->status, ['revoked', 'lost'], true)) {
            throw new \InvalidArgumentException("This device is {$device->status}; pair it again with a new code instead.");
        }
    }

    private function assignInternal(ScannerDevice $device, Event $event, ?EventGate $gate, ?string $staffUserId): ScannerDeviceAssignment
    {
        ScannerDeviceAssignment::where('device_id', $device->id)->where('status', 'active')
            ->update(['status' => 'ended', 'effective_until' => now()]);

        $assignment = ScannerDeviceAssignment::create([
            'device_id' => $device->id,
            'event_id' => $event->id,
            'gate_id' => $gate?->id,
            'staff_user_id' => $staffUserId,
            'effective_from' => now(),
            'status' => 'active',
            'assigned_by' => auth()->id(),
        ]);
        $device->unsetRelation('currentAssignment');

        return $assignment;
    }

    /** @return array{0: string, 1: DeviceCredential} */
    private function issueCredential(ScannerDevice $device, ?string $eventId, ?string $gateId, ?string $rotatedFrom = null): array
    {
        $plain = Str::random(48);
        $credential = DeviceCredential::create([
            'device_id' => $device->id,
            'token_hash' => hash('sha256', $plain),
            'scopes' => $device->device_type === 'kiosk' ? ['kiosk'] : ['scan', 'sync'],
            'event_id' => $eventId,
            'gate_id' => $gateId,
            'issued_at' => now(),
            'expires_at' => now()->addDays(config('ems.devices.credential_days')),
            'rotated_from_id' => $rotatedFrom,
        ]);

        return [$device->id.'.'.$plain, $credential];
    }

    private function history(ScannerDevice $device, ?string $from, string $to, ?string $reason): void
    {
        DeviceStatusHistory::create([
            'device_id' => $device->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_id' => auth()->id(),
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    private function failed(?DeviceEnrollmentToken $token, string $why): never
    {
        $this->audit->log('device.enroll_failed', $token, [], [], $why, $token?->event_id);
        throw new EnrollmentFailed('Invalid, expired or already used pairing code.');
    }
}
