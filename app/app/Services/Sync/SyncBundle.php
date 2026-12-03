<?php

namespace App\Services\Sync;

use App\Actions\Checkins\AdmissionProjector;
use App\Actions\Tickets\SeatGroupCapacity;
use App\Models\Event;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

/**
 * Moves an event's data between cloud and on-site servers, as a file (USB
 * stick / scp) or over the sync API. Rules:
 *  - Mutable rows: last-writer-wins on (updated_at, row_version).
 *  - Append-only rows (check-ins, audit, status changes): insert-if-missing.
 *  - Raw column values are copied, so encrypted personal data stays encrypted
 *    (both servers must share APP_KEY and EMS_BLIND_INDEX_KEY).
 *  - Private keys are never exported. Only public signing keys travel.
 *
 * File format v2 (gzip, one JSON object per line) — streamed in both directions
 * so memory stays flat no matter how big the event is:
 *   {"manifest": {format, event_id, origin, generated_at, since}}
 *   {"t": "<table>", "rows": [ ...up to 1000 rows... ]}          (repeated)
 *   {"end": {counts, sha256, signature}}
 * sha256 covers every byte before the "end" line; signature = HMAC(EMS_SYNC_SECRET, sha256).
 */
class SyncBundle
{
    public const FORMAT = 2;

    private const CHUNK = 1000;

    /** table => [mode, timestamp column used for "since"] in dependency order */
    private const TABLES = [
        'users' => ['lww', 'updated_at'],
        'venues' => ['lww', 'updated_at'],
        'venue_zones' => ['lww', 'updated_at'],
        'venue_seats' => ['lww', 'updated_at'],
        'gates' => ['lww', 'updated_at'],
        'venue_gates' => ['lww', 'updated_at'],
        'form_templates' => ['lww', 'updated_at'],
        'form_template_fields' => ['lww', 'updated_at'],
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
        // The photo file stays on the server that took it (encrypted with that server's key); without the file the
        // path would only make the other server show a broken selfie.
        'attendees' => ['selfie_path'],
    ];

    public function __construct(private AdmissionProjector $projector, private SeatGroupCapacity $capacity) {}

    /**
     * Writes the bundle to a gzip file and returns its manifest + counts.
     *
     * @return array{path: string, counts: array<string,int>, sha256: string}
     */
    public function exportToFile(Event $event, ?string $since, string $path): array
    {
        $secret = $this->secret();
        @mkdir(dirname($path), 0700, true);
        $plainPath = $path.'.plain';
        try {
            $result = $this->writePlain($event, $since, $plainPath, $secret);
            BundleCipher::encryptFile($plainPath, $path, $secret); // at rest the file is unreadable without the secret
        } finally {
            @unlink($plainPath);
        }

        return ['path' => $path] + $result;
    }

    /** @return array{counts: array<string,int>, sha256: string} */
    private function writePlain(Event $event, ?string $since, string $path, string $secret): array
    {
        $gz = gzopen($path, 'wb6');
        if ($gz === false) {
            throw new RuntimeException("Cannot write {$path}");
        }
        $hash = hash_init('sha256');
        $write = function (array $line) use ($gz, $hash) {
            $json = json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            hash_update($hash, $json);
            gzwrite($gz, $json);
        };

        $write(['manifest' => [
            'format' => self::FORMAT,
            'event_id' => $event->id,
            'origin' => config('ems.origin'),
            'generated_at' => now()->toIso8601String(),
            'since' => $since,
        ]]);

        $roles = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_type', User::class)->get(['model_id', 'name'])->groupBy('model_id');

        $counts = [];
        try {
            foreach (self::TABLES as $table => [, $tsColumn]) {
                $counts[$table] = 0;
                $query = $this->scope($table, $event)->select("{$table}.*");
                if ($since) {
                    $query->where("{$table}.{$tsColumn}", '>=', $since);
                }
                $buffer = [];
                foreach ($query->lazyById(self::CHUNK, "{$table}.id", 'id') as $r) {
                    $row = (array) $r;
                    foreach (self::EXCLUDE_COLUMNS[$table] ?? [] as $c) {
                        unset($row[$c]);
                    }
                    unset($row['remember_token']);
                    if ($table === 'users') {
                        $row['_roles'] = $roles->get($row['id'])?->pluck('name')->all() ?? [];
                    }
                    $buffer[] = $row;
                    if (count($buffer) === self::CHUNK) {
                        $write(['t' => $table, 'rows' => $buffer]);
                        $counts[$table] += count($buffer);
                        $buffer = [];
                    }
                }
                if ($buffer) {
                    $write(['t' => $table, 'rows' => $buffer]);
                    $counts[$table] += count($buffer);
                }
            }
            $digest = hash_final($hash);
            gzwrite($gz, json_encode(['end' => [
                'counts' => $counts,
                'sha256' => $digest,
                'signature' => hash_hmac('sha256', $digest, $secret),
            ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
        } finally {
            gzclose($gz);
        }

        return ['counts' => $counts, 'sha256' => $digest];
    }

    /**
     * Verifies the whole file first (checksum + signature), then applies it.
     *
     * @return array{event_id: string, counts: array<string,int>}
     */
    public function importFile(string $path): array
    {
        if (! BundleCipher::isEncrypted($path)) {
            return $this->importPlain($path); // bundles exported before encryption (still HMAC-verified)
        }
        $plain = self::tempPath('decrypted');
        try {
            BundleCipher::decryptFile($path, $plain, $this->secret());

            return $this->importPlain($plain);
        } finally {
            @unlink($plain);
        }
    }

    /** @return array{event_id: string, counts: array<string,int>} */
    private function importPlain(string $path): array
    {
        $manifest = $this->verify($path);
        if (! DB::table('roles')->exists()) {
            (new RolesAndPermissionsSeeder)->run();
        }

        // Staff accounts come from the cloud; a different local account with the same email must be resolved by a person.
        foreach ($this->lines($path) as $line) {
            if (($line['t'] ?? null) === 'users') {
                $this->guardStaffConflicts($line['rows']);
            }
        }

        $counts = array_fill_keys(array_keys(self::TABLES), 0);
        $newCheckins = [];
        DB::transaction(function () use ($path, &$counts, &$newCheckins) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            try {
                foreach ($this->lines($path) as $line) {
                    $table = $line['t'] ?? null;
                    if (! $table) {
                        continue;
                    }
                    if (! isset(self::TABLES[$table])) {
                        throw new RuntimeException("Unknown table {$table} in bundle.");
                    }
                    foreach (array_chunk($line['rows'], 500) as $chunk) {
                        $counts[$table] += self::TABLES[$table][0] === 'append'
                            ? $this->insertMissing($table, $chunk, $newCheckins)
                            : $this->upsertNewer($table, $chunk);
                    }
                }
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        });

        // Rebuild derived data on this side (newly arrived check-ins in scan order).
        foreach (array_chunk($newCheckins, 1000) as $ids) {
            DB::table('checkin_events')->whereIn('id', $ids)->orderBy('device_scanned_at')->get()
                ->each(fn ($row) => $this->projector->apply($row));
        }
        foreach (DB::table('seat_groups')->where('event_id', $manifest['event_id'])->pluck('id') as $sg) {
            $this->capacity->reconcile($sg);
        }
        $this->mergeDuplicateConflicts($manifest['event_id']);

        return ['event_id' => $manifest['event_id'], 'counts' => $counts];
    }

    /**
     * Both servers raise their own conflict for the same incident when they see each other's check-ins, and sync
     * then copies each one across. Keep one open conflict per ticket and type: the lowest id, the same choice on
     * both servers, with the others' check-ins and devices merged in. The duplicates are dismissed, and that
     * dismissal syncs back, so both sides converge.
     */
    private function mergeDuplicateConflicts(string $eventId): void
    {
        $dupes = DB::table('admission_conflicts')->where('event_id', $eventId)->where('status', 'open')
            ->groupBy('ticket_id', 'type')->havingRaw('COUNT(*) > 1')->get(['ticket_id', 'type']);
        foreach ($dupes as $d) {
            $all = DB::table('admission_conflicts')->where('event_id', $eventId)->where('ticket_id', $d->ticket_id)
                ->where('type', $d->type)->where('status', 'open')->orderBy('id')->get();
            $keep = $all->first();
            $merge = fn (string $col) => array_values(array_unique(array_merge(
                ...$all->map(fn ($c) => json_decode($c->{$col}, true) ?: [])->all())));
            $now = now()->format('Y-m-d H:i:s.v');
            DB::table('admission_conflicts')->where('id', $keep->id)->update([
                'checkin_ids' => json_encode($merge('checkin_ids')), 'device_ids' => json_encode($merge('device_ids')), 'updated_at' => $now,
            ]);
            DB::table('admission_conflicts')->whereIn('id', $all->slice(1)->pluck('id'))->update([
                'status' => 'dismissed', 'notes' => "Same incident as conflict {$keep->id} (raised on both servers).", 'updated_at' => $now,
            ]);
        }
    }

    /** Pass 1: checksum + signature over the whole file before anything is written. */
    private function verify(string $path): array
    {
        $gz = @gzopen($path, 'rb');
        if ($gz === false) {
            throw new RuntimeException("Cannot read {$path}");
        }
        $hash = hash_init('sha256');
        $manifest = null;
        $end = null;
        try {
            while (($raw = $this->readLine($gz)) !== null) {
                $line = $this->decode($raw);
                if (isset($line['end'])) {
                    $end = $line['end'];
                    break;
                }
                hash_update($hash, $raw);
                $manifest ??= $line['manifest'] ?? null;
            }
        } finally {
            gzclose($gz);
        }
        if (! $manifest || ($manifest['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Not a KOJC EMS sync bundle (format '.self::FORMAT.'). Re-export it from an up-to-date server.');
        }
        $digest = hash_final($hash);
        if (! $end || ! hash_equals((string) ($end['sha256'] ?? ''), $digest)
            || ! hash_equals(hash_hmac('sha256', $digest, $this->secret()), (string) ($end['signature'] ?? ''))) {
            throw new RuntimeException('Sync bundle signature/checksum mismatch (file damaged, incomplete, or from a server with a different EMS_SYNC_SECRET). Refusing to import.');
        }

        return $manifest;
    }

    /** Pass 2: decoded lines (memory holds one chunk at a time). */
    private function lines(string $path): \Generator
    {
        $gz = gzopen($path, 'rb');
        try {
            while (($raw = $this->readLine($gz)) !== null) {
                $line = $this->decode($raw);
                if (isset($line['end'])) {
                    return;
                }
                yield $line;
            }
        } finally {
            gzclose($gz);
        }
    }

    /** gzgets() needs a max length; chunks can be several MB, so read until newline. */
    private function readLine($gz): ?string
    {
        $line = '';
        while (! gzeof($gz)) {
            $part = gzgets($gz, 1 << 20);
            if ($part === false) {
                break;
            }
            $line .= $part;
            if (str_ends_with($part, "\n")) {
                return $line;
            }
        }

        return $line === '' ? null : $line;
    }

    private function decode(string $raw): array
    {
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Sync bundle is damaged (invalid line).');
        }
    }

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
            DB::table($table)->insert($inserts);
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
            array_push($newCheckins, ...array_column($new, 'id'));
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
            'venue_zones', 'venue_gates' => $q->where("{$table}.venue_id", $event->venue_id),
            'venue_seats' => $q->whereIn('venue_zone_id', DB::table('venue_zones')->where('venue_id', $event->venue_id)->select('id')),
            'form_templates', 'form_template_fields' => $q,
            'gates' => $q->whereIn('id', DB::table('venue_gates')->where('venue_id', $event->venue_id)->whereNotNull('gate_id')->select('gate_id')),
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
        return self::signHash($method, $path, $timestamp, hash('sha256', $body));
    }

    /** Same as sign(), from the body's sha256 (lets big files be signed without loading them). */
    public static function signHash(string $method, string $path, string $timestamp, string $bodySha256): string
    {
        return hash_hmac('sha256', strtoupper($method)."\n{$path}\n{$timestamp}\n".$bodySha256, (string) config('ems.sync.secret'));
    }

    /** A fresh temp path for bundles (deleted by callers after use). */
    public static function tempPath(string $prefix): string
    {
        $dir = storage_path('app/private/sync');
        @mkdir($dir, 0700, true);

        return $dir.'/'.$prefix.'-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(4)).'.kems';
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
