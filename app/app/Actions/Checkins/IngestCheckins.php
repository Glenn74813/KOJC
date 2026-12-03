<?php

namespace App\Actions\Checkins;

use App\Events\CheckinsRecorded;
use App\Models\Event;
use App\Models\ScannerDevice;
use App\Models\ScannerDeviceAssignment;
use App\Models\User;
use App\Support\Permissions;
use App\Support\ResultCode;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Receives queued scans from a device. Idempotent: the device-generated ULID
 * is the primary key, so retries are ignored. Original device timestamps are
 * kept; the server only adds `received_at`. Newly stored events update the
 * admissions projection and may raise admission conflicts.
 */
class IngestCheckins
{
    public function __construct(private AdmissionProjector $projector) {}

    /** @return array{acked: list<string>, rejected: array<string, string>} */
    public function handle(ScannerDevice $device, array $events): array
    {
        $acked = [];
        $rejected = [];
        $rows = [];
        $now = now();
        $eventIds = [];

        foreach ($events as $e) {
            $id = is_array($e) && is_string($e['id'] ?? null) ? strtolower($e['id']) : '';
            $v = Validator::make(is_array($e) ? $e : [], [
                'id' => ['required', 'string', 'size:26'],
                'event_id' => ['required', 'string', 'size:26'],
                'ticket_id' => ['nullable', 'string', 'size:26'],
                'raw_code_hash' => ['nullable', 'string', 'max:64'],
                'input_method' => ['required', 'in:'.implode(',', ResultCode::INPUT_METHODS)],
                'direction' => ['required', 'in:in,out'],
                'result_code' => ['required', 'in:'.implode(',', ResultCode::ALL)],
                'seat_group_id' => ['nullable', 'string', 'size:26'],
                'assigned_gate_id' => ['nullable', 'string', 'size:26'],
                'scanned_gate_id' => ['nullable', 'string', 'size:26'],
                'operator_user_id' => ['nullable', 'string', 'size:26'],
                'override_by' => ['nullable', 'string', 'size:26'],
                'override_reason' => ['nullable', 'string', 'max:500', 'required_with:override_by'],
                'overrides_checkin_id' => ['nullable', 'string', 'size:26'],
                'device_scanned_at' => ['required', 'integer', 'min:0'], // unix ms on the device
                'config_version' => ['nullable', 'integer'],
            ]);
            if ($id === '' || $v->fails() || ! Str::isUlid($id)) {
                $rejected[$id ?: 'unknown-'.count($rejected)] = $v->errors()->first() ?: 'invalid id';

                continue;
            }
            $d = $v->validated();
            $rows[$id] = [
                'id' => $id,
                'event_id' => $d['event_id'],
                'ticket_id' => $d['ticket_id'] ?? null,
                'raw_code_hash' => $d['raw_code_hash'] ?? null,
                'input_method' => $d['input_method'],
                'direction' => $d['direction'],
                'result_code' => $d['result_code'],
                'admitted' => in_array($d['result_code'], ResultCode::ADMITTING, true),
                'seat_group_id' => $d['seat_group_id'] ?? null,
                'assigned_gate_id' => $d['assigned_gate_id'] ?? null,
                'scanned_gate_id' => $d['scanned_gate_id'] ?? null,
                'device_id' => $device->id, // never trust a device id from the payload
                'operator_user_id' => $d['operator_user_id'] ?? null,
                'override_by' => $d['override_by'] ?? null,
                'override_reason' => $d['override_reason'] ?? null,
                'overrides_checkin_id' => $d['overrides_checkin_id'] ?? null,
                'device_scanned_at' => $this->scanTime((int) $d['device_scanned_at'], $now),
                'received_at' => $now->format('Y-m-d H:i:s.v'),
                'config_version' => isset($d['config_version']) ? (int) $d['config_version'] : null,
                'origin' => 'device:'.$device->id,
            ];
            $eventIds[$d['event_id']] = true;
        }

        // Only scans for events this device has been assigned to (now or earlier, so an offline queue from a
        // previous assignment still uploads) are stored; a device cannot write into another event.
        $known = Event::whereIn('id', array_keys($eventIds))->pluck('id')->flip();
        $assigned = ScannerDeviceAssignment::where('device_id', $device->id)
            ->whereIn('event_id', array_keys($eventIds))->pluck('event_id')->flip();
        // A scanned ticket may not change another event's admissions. A ticket this server does not know yet
        // (issued after the last sync, or the phone failed over to a server that is behind) is kept: the phone
        // verified its signed QR, and rejecting would make the phone drop a real admission.
        $ticketEvents = DB::table('tickets')->whereIn('id', array_filter(array_column($rows, 'ticket_id')))->pluck('event_id', 'id');
        // An override must name a user who may approve overrides.
        $approvers = $this->approvers(array_filter(array_column($rows, 'override_by')));
        foreach ($rows as $id => $row) {
            $reason = match (true) {
                ! isset($known[$row['event_id']]) => 'unknown event',
                ! isset($assigned[$row['event_id']]) => 'device is not assigned to this event',
                $row['ticket_id'] !== null && isset($ticketEvents[$row['ticket_id']]) && $ticketEvents[$row['ticket_id']] !== $row['event_id']
                    && ($row['admitted'] || $row['result_code'] === ResultCode::EXIT_OK) => 'ticket is not in this event',
                $row['override_by'] !== null && ! isset($approvers[$row['override_by']]) => 'override_by may not approve overrides',
                default => null,
            };
            if ($reason) {
                $rejected[$id] = $reason;
                unset($rows[$id]);
            }
        }

        if ($rows) {
            $existing = DB::table('checkin_events')->whereIn('id', array_keys($rows))->pluck('id')->flip();
            $new = array_values(array_diff_key($rows, $existing->all()));
            foreach (array_chunk($new, 500) as $chunk) {
                DB::table('checkin_events')->insertOrIgnore($chunk);
            }
            usort($new, fn ($a, $b) => strcmp($a['device_scanned_at'], $b['device_scanned_at']));
            foreach ($new as $row) {
                $this->projector->apply((object) $row);
            }
            $acked = array_keys($rows);

            $device->forceFill(['last_sync_at' => $now])->saveQuietly();

            foreach (collect($new)->groupBy('event_id') as $eventId => $batch) {
                CheckinsRecorded::dispatch($eventId, [
                    'count' => $batch->count(),
                    'admitted' => $batch->where('admitted', true)->count(),
                    'by_gate' => $batch->groupBy('scanned_gate_id')->map->count(),
                ]);
            }
        }

        return ['acked' => $acked, 'rejected' => $rejected];
    }

    /** @return array<string, true> ids (of the given ones) of users holding checkins.override or Super Admin */
    private function approvers(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return User::whereIn('id', array_unique($ids))->get()
            ->filter(fn (User $u) => $u->hasRole(Permissions::SUPER_ADMIN) || $u->hasPermissionTo('checkins.override'))
            ->mapWithKeys(fn (User $u) => [$u->id => true])->all();
    }

    /**
     * The phone's scan time, or the time it arrived when the phone's clock is impossible (before 2020 or more than a
     * day ahead): the scan is kept, never dropped, and the database never gets a date it cannot store.
     */
    private function scanTime(int $ms, Carbon $now): string
    {
        $valid = $ms >= 1_577_836_800_000 && $ms <= $now->getTimestampMs() + 86_400_000;

        return ($valid ? Carbon::createFromTimestampMs($ms) : $now)->format('Y-m-d H:i:s.v');
    }
}
