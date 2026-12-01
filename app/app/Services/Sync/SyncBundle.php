<?php

namespace App\Services\Sync;

use App\Actions\Checkins\AdmissionProjector;
use App\Actions\Tickets\SeatGroupCapacity;
use App\Models\Event;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Moves an event's data between cloud and on-site servers, as a file (USB
 * stick / scp) or over the sync API. Rules:
 *  - Mutable rows: last-writer-wins on (updated_at, row_version).
 *  - Append-only rows (check-ins, audit, status changes): insert-if-missing.
 *  - Raw column values are copied, so encrypted personal data stays encrypted
 *    (both servers must share APP_KEY and EMS_BLIND_INDEX_KEY).
 *  - Private keys are never exported. Only public signing keys travel.
 */
class SyncBundle
{
    public const FORMAT = 1;

    /** table => [mode, timestamp column used for "since"] in dependency order */
    private const TABLES = [
        'users' => ['lww', 'updated_at'],
        'venues' => ['lww', 'updated_at'],
        'venue_zones' => ['lww', 'updated_at'],
        'events' => ['lww', 'updated_at'],
        'event_sessions' => ['lww', 'updated_at'],
        'event_gates' => ['lww', 'updated_at'],
        'seat_groups' => ['lww', 'updated_at'],
        'seat_group_gate_access' => ['lww', 'updated_at'],
        'ticket_types' => ['lww', 'updated_at'],
        'registration_forms' => ['lww', 'updated_at'],
        'registration_form_fields' => ['lww', 'updated_at'],
        'registrations' => ['lww', 'updated_at'],
        'attendees' => ['lww', 'updated_at'],
        'signing_keys' => ['lww', 'updated_at'],
        'tickets' => ['lww', 'updated_at'],
        'ticket_status_changes' => ['append', 'changed_at'],
        'scanner_devices' => ['lww', 'updated_at'],
        'scanner_device_assignments' => ['lww', 'updated_at'],
        'device_enrollment_tokens' => ['lww', 'updated_at'],
        'device_credentials' => ['lww', 'updated_at'],
        'device_status_history' => ['append', 'created_at'],
        'checkin_events' => ['append', 'received_at'],
        'admission_conflicts' => ['lww', 'updated_at'],
        'audit_logs' => ['append', 'created_at'],
    ];

    private const EXCLUDE_COLUMNS = [
        'seat_group_gate_access' => ['primary_guard'], // generated column
        'ticket_status_changes' => ['seq'],            // server-local sequence
    ];

    public function __construct(private AdmissionProjector $projector, private SeatGroupCapacity $capacity) {}

    public function export(Event $event, ?string $since = null): array
    {
        $tables = [];
        foreach (self::TABLES as $table => [$mode, $tsColumn]) {
            $query = $this->scope($table, $event);
            if ($since) {
                $query->where("{$table}.{$tsColumn}", '>=', $since);
            }
            $rows = $query->select("{$table}.*")->get()->map(function ($r) use ($table) {
                $row = (array) $r;
                foreach (self::EXCLUDE_COLUMNS[$table] ?? [] as $c) {
                    unset($row[$c]);
                }
                unset($row['remember_token']);

                return $row;
            });
            if ($table === 'users') {
                $roles = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                    ->where('model_type', User::class)->get(['model_id', 'name'])->groupBy('model_id');
                $rows = $rows->map(fn ($u) => $u + ['_roles' => $roles->get($u['id'])?->pluck('name')->all() ?? []]);
            }
            $tables[$table] = $rows->values()->all();
        }

        $data = ['tables' => $tables];
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return [
            'manifest' => [
                'format' => self::FORMAT,
                'event_id' => $event->id,
                'origin' => config('ems.origin'),
                'generated_at' => now()->toIso8601String(),
                'since' => $since,
                'counts' => array_map('count', $tables),
                'sha256' => hash('sha256', $json),
            ],
            'signature' => hash_hmac('sha256', hash('sha256', $json), $this->secret()),
            'data' => $data,
        ];
    }

    /** @return array<string, int> rows inserted or updated per table */
    public function import(array $bundle): array
    {
        $json = json_encode($bundle['data'] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $hash = hash('sha256', $json);
        if (($bundle['manifest']['sha256'] ?? null) !== $hash
            || ! hash_equals(hash_hmac('sha256', $hash, $this->secret()), (string) ($bundle['signature'] ?? ''))) {
            throw new RuntimeException('Sync bundle signature/checksum mismatch. Refusing to import.');
        }
        if (($bundle['manifest']['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Unsupported sync bundle format.');
        }

        $this->guardStaffConflicts($bundle['data']['tables']['users'] ?? []);
        if (! DB::table('roles')->exists()) {
            (new RolesAndPermissionsSeeder)->run();
        }

        $counts = [];
        $newCheckins = [];
        DB::transaction(function () use ($bundle, &$counts, &$newCheckins) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            try {
                foreach (self::TABLES as $table => [$mode]) {
                    $rows = $bundle['data']['tables'][$table] ?? [];
                    $counts[$table] = 0;
                    foreach (array_chunk($rows, 500) as $chunk) {
                        $counts[$table] += $mode === 'append'
                            ? $this->insertMissing($table, $chunk, $newCheckins)
                            : $this->upsertNewer($table, $chunk);
                    }
                }
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        });

        // Rebuild derived data on this side.
        usort($newCheckins, fn ($a, $b) => strcmp($a->device_scanned_at, $b->device_scanned_at));
        foreach ($newCheckins as $row) {
            $this->projector->apply($row);
        }
        $eventId = $bundle['manifest']['event_id'];
        foreach (DB::table('seat_groups')->where('event_id', $eventId)->pluck('id') as $sg) {
            $this->capacity->reconcile($sg);
        }

        return $counts;
    }

    /** Staff accounts come from the cloud. A different local account with the same email must be resolved by a person. */
    private function guardStaffConflicts(array $users): void
    {
        $byEmail = collect($users)->pluck('id', 'email');
        $clashes = DB::table('users')->whereIn('email', $byEmail->keys())->get(['id', 'email'])
            ->filter(fn ($u) => $byEmail[$u->email] !== $u->id)->pluck('email');
        if ($clashes->isNotEmpty()) {
            throw new RuntimeException('Local staff account(s) '.$clashes->implode(', ').' conflict with accounts from the other server. '
                .'On-site servers must not create their own staff accounts: remove the local account(s) (or start from an empty database) and import again.');
        }
    }

    private function upsertNewer(string $table, array $rows): int
    {
        $roles = [];
        if ($table === 'users') {
            foreach ($rows as $i => $r) {
                $roles[$r['id']] = $r['_roles'] ?? [];
                unset($rows[$i]['_roles']);
            }
        }
        $ids = array_column($rows, 'id');
        $existing = DB::table($table)->whereIn('id', $ids)->get(['id', 'updated_at', 'row_version'])->keyBy('id');
        $changed = 0;
        $now = now();
        $inserts = [];
        $touched = [];
        foreach ($rows as $row) {
            $row['synced_at'] = $now;
            $current = $existing->get($row['id']);
            if (! $current) {
                $inserts[] = $row;
            } elseif ([(string) $row['updated_at'], (int) $row['row_version']] > [(string) $current->updated_at, (int) $current->row_version]) {
                DB::table($table)->where('id', $row['id'])->update($row);
            } else {
                continue;
            }
            $changed++;
            $touched[] = $row['id'];
        }
        if ($inserts) {
            DB::table($table)->insert($inserts); // one statement per chunk
        }
        if ($table === 'users') {
            foreach ($touched as $id) {
                User::find($id)?->syncRoles($roles[$id] ?? []);
            }
        }

        return $changed;
    }

    private function insertMissing(string $table, array $rows, array &$newCheckins): int
    {
        $existing = DB::table($table)->whereIn('id', array_column($rows, 'id'))->pluck('id')->flip();
        $new = array_values(array_filter($rows, fn ($r) => ! isset($existing[$r['id']])));
        if (! $new) {
            return 0;
        }
        if ($table === 'checkin_events') {
            foreach ($new as $r) {
                $newCheckins[] = (object) $r;
            }
        }
        DB::table($table)->insertOrIgnore($new);

        return count($new);
    }

    private function scope(string $table, Event $event)
    {
        $id = $event->id;
        $q = DB::table($table);

        return match ($table) {
            'users', 'signing_keys' => $q,
            'venues' => $q->where('id', $event->venue_id),
            'venue_zones' => $q->where('venue_id', $event->venue_id),
            'events' => $q->where('id', $id),
            'seat_group_gate_access' => $q->join('seat_groups as sg', 'sg.id', '=', 'seat_group_gate_access.seat_group_id')->where('sg.event_id', $id),
            'registration_form_fields' => $q->join('registration_forms as f', 'f.id', '=', 'registration_form_fields.form_id')->where('f.event_id', $id),
            'scanner_devices' => $q->whereIn('id', DB::table('scanner_device_assignments')->where('event_id', $id)->select('device_id')),
            'device_credentials', 'device_status_history' => $q->whereIn("{$table}.device_id", DB::table('scanner_device_assignments')->where('event_id', $id)->select('device_id')),
            default => $q->where("{$table}.event_id", $id),
        };
    }

    public static function sign(string $method, string $path, string $timestamp, string $body): string
    {
        return hash_hmac('sha256', strtoupper($method)."\n{$path}\n{$timestamp}\n".hash('sha256', $body), (string) config('ems.sync.secret'));
    }

    private function secret(): string
    {
        $secret = config('ems.sync.secret');
        if (! $secret) {
            throw new RuntimeException('EMS_SYNC_SECRET is not configured.');
        }

        return $secret;
    }
}
