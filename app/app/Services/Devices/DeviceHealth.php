<?php

namespace App\Services\Devices;

use App\Models\ScannerDevice;

class DeviceHealth
{
    /** @return list<string> flags: revoked, suspended, offline, stale_config, pending_uploads, low_battery, lease_expired, unassigned */
    public static function flags(ScannerDevice $d, ?int $eventConfigVersion): array
    {
        $flags = [];
        $stale = now()->subMinutes(config('ems.devices.stale_after_minutes'));
        if (in_array($d->status, ['revoked', 'lost', 'suspended'], true)) {
            $flags[] = $d->status;
        }
        if (! $d->last_seen_at || $d->last_seen_at < $stale) {
            $flags[] = 'offline';
        }
        if ($eventConfigVersion !== null && $d->config_version !== null && $d->config_version < $eventConfigVersion) {
            $flags[] = 'stale_config';
        }
        if ($d->pending_queue_count > 0) {
            $flags[] = 'pending_uploads';
        }
        if ($d->battery_level !== null && $d->battery_level < config('ems.devices.low_battery_percent') && ! $d->battery_charging) {
            $flags[] = 'low_battery';
        }
        if ($d->lease_expires_at && $d->lease_expires_at->isPast()) {
            $flags[] = 'lease_expired';
        }
        if ($d->relationLoaded('currentCredential') && $d->currentCredential?->expires_at?->isPast()) {
            $flags[] = 'key_expired';
        }
        if ($d->renewal_allowed_until?->isFuture()) {
            $flags[] = 'key_renewal_pending'; // "Renew expired key" pressed; clears when the phone takes its new key
        } elseif ($d->rotation_requested_at !== null && ! in_array('key_expired', $flags, true)) {
            $flags[] = 'key_rotation_pending'; // "Rotate key" pressed; clears when the phone takes its new key
        }

        return $flags;
    }

    public static function present(ScannerDevice $d, ?int $eventConfigVersion): array
    {
        $a = $d->currentAssignment;

        return [
            'id' => $d->id,
            'name' => $d->name,
            'device_uuid' => $d->device_uuid,
            'device_type' => $d->device_type,
            'status' => $d->status,
            'platform' => $d->platform,
            'app_version' => $d->app_version,
            'battery_level' => $d->battery_level,
            'battery_charging' => $d->battery_charging,
            'pending_queue_count' => $d->pending_queue_count,
            'local_ticket_count' => $d->local_ticket_count,
            'config_version' => $d->config_version,
            'last_seen_at' => $d->last_seen_at,
            'last_sync_at' => $d->last_sync_at,
            'lease_expires_at' => $d->lease_expires_at,
            'force_sync_requested_at' => $d->force_sync_requested_at,
            'key_expires_at' => $d->relationLoaded('currentCredential') ? $d->currentCredential?->expires_at : null,
            'renewal_allowed_until' => $d->renewal_allowed_until,
            'rotation_requested_at' => $d->rotation_requested_at,
            'gate' => $a?->gate ? ['id' => $a->gate->id, 'label' => $a->gate->gate_code.' – '.$a->gate->name] : null,
            'staff' => $a?->staff?->name,
            'staff_id' => $a?->staff_user_id,
            'flags' => self::flags($d, $eventConfigVersion),
        ];
    }
}
