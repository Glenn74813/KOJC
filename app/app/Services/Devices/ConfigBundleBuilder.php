<?php

namespace App\Services\Devices;

use App\Models\Event;
use App\Models\ScannerDevice;
use App\Models\SeatGroupGateAccess;
use App\Models\SigningKey;
use App\Models\User;
use App\Services\Credentials\KeyStore;
use App\Support\BlindIndex;
use App\Support\Permissions;

/**
 * The signed event configuration a scanner needs to decide admission offline:
 * gates, seat groups, gate access windows, ticket-verification public keys,
 * supervisor PIN hashes and the device's own assignment and lease.
 * Signed with the `bundle` key (never the ticket key).
 */
class ConfigBundleBuilder
{
    /** PBKDF2 rounds for new supervisor PINs (OWASP 2023 for PBKDF2-SHA256). PINs set earlier keep LEGACY_PIN_ITERATIONS. */
    public const PIN_ITERATIONS = 600000;

    public const LEGACY_PIN_ITERATIONS = 100000;

    public function __construct(private KeyStore $keys) {}

    /** @return array{payload: string, kid: int, signature: string} */
    public function build(ScannerDevice $device): array
    {
        $assignment = $device->currentAssignment()->with('gate')->first();
        $event = $assignment ? Event::with(['gates', 'seatGroups', 'ticketTypes'])->find($assignment->event_id) : null;

        // Every successful config fetch renews the offline lease.
        $lease = now()->addHours($event?->device_lease_hours ?? 12);
        $device->forceFill(['lease_expires_at' => $lease])->saveQuietly();

        $payload = [
            'v' => 1,
            'issued_at' => now()->toIso8601String(),
            'server_time_ms' => (int) floor(microtime(true) * 1000),
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
                'type' => $device->device_type,
                'gate_id' => $assignment?->gate_id,
                'staff_user_id' => $assignment?->staff_user_id,
                'lease_expires_at' => $lease->toIso8601String(),
            ],
            'event' => $event ? [
                'id' => $event->id,
                'name' => $event->name,
                'status' => $event->status,
                'starts_at' => $event->starts_at->toIso8601String(),
                'ends_at' => $event->ends_at->toIso8601String(),
                'reentry_policy' => $event->reentry_policy,
                'duplicate_window_seconds' => $event->duplicate_window_seconds,
                'config_version' => $event->config_version,
                'phone_salt' => BlindIndex::scannerSalt($event->id),
            ] : null,
            'gates' => $event ? $event->gates->map(fn ($g) => [
                'id' => $g->id, 'code' => $g->gate_code, 'name' => $g->name, 'type' => $g->gate_type, 'status' => $g->status,
            ])->values() : [],
            'seat_groups' => $event ? $event->seatGroups->map(fn ($s) => [
                'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'color' => $s->color, 'status' => $s->status,
                'allow_walkin' => $s->allow_walkin,
            ])->values() : [],
            'access' => $event ? SeatGroupGateAccess::whereIn('seat_group_id', $event->seatGroups->pluck('id'))->get()
                ->map(fn ($a) => [
                    'seat_group_id' => $a->seat_group_id,
                    'gate_id' => $a->gate_id,
                    'is_primary' => $a->is_primary,
                    'from' => $a->effective_from?->toIso8601String(),
                    'until' => $a->effective_until?->toIso8601String(),
                ])->values() : [],
            'ticket_types' => $event ? $event->ticketTypes->map(fn ($t) => [
                'id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'is_walkin' => $t->is_walkin, 'reentry_allowed' => $t->reentry_allowed,
            ])->values() : [],
            'keys' => SigningKey::whereIn('purpose', ['ticket', 'walkin'])->get()->map(fn ($k) => [
                'kid' => $k->kid, 'purpose' => $k->purpose, 'public_key' => $k->public_key, 'status' => $k->status,
            ])->values(),
            'supervisors' => $event ? $this->supervisors() : [],
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        [$kid, $signature] = $this->keys->sign('bundle', $json);

        return ['payload' => $json, 'kid' => $kid, 'signature' => base64_encode($signature)];
    }

    /** Users who may authorize overrides offline (they must have set a scanner PIN). */
    private function supervisors(): array
    {
        return User::permission('checkins.override')
            ->orWhereHas('roles', fn ($q) => $q->where('name', Permissions::SUPER_ADMIN))
            ->get()
            ->filter(fn (User $u) => $u->isActive() && $u->hasScannerPin())
            ->map(fn (User $u) => [
                'user_id' => $u->id,
                'name' => $u->name,
                'pin_salt' => $u->scanner_pin_salt,
                'pin_hash' => $u->scanner_pin_hash,
                'iterations' => $u->scanner_pin_iterations ?? self::LEGACY_PIN_ITERATIONS,
            ])->values()->all();
    }

    public static function hashPin(string $pin, string $salt, int $iterations = self::PIN_ITERATIONS): string
    {
        return hash_pbkdf2('sha256', $pin, $salt, $iterations, 64);
    }
}
