<?php

namespace App\Actions\Checkins;

use App\Models\AdmissionConflict;
use App\Models\Event;
use App\Support\ResultCode;
use Illuminate\Support\Facades\DB;

/**
 * Maintains `ticket_admissions` (who is inside) from check-in events and
 * detects admissions that should not have happened (e.g. the same ticket
 * admitted by two disconnected phones).
 */
class AdmissionProjector
{
    private array $policies = [];

    public function apply(object $e): void
    {
        if (! $e->ticket_id) {
            return;
        }
        $admits = in_array($e->result_code, ResultCode::ADMITTING, true);
        $exits = $e->result_code === ResultCode::EXIT_OK;
        if (! $admits && ! $exits) {
            return;
        }

        DB::transaction(function () use ($e, $admits) {
            // An exit scan of a ticket that never entered changes nothing (and must not make phones answer DUPLICATE).
            if (! $admits && ! DB::table('ticket_admissions')->where('ticket_id', $e->ticket_id)->exists()) {
                return;
            }
            DB::table('ticket_admissions')->insertOrIgnore([
                'ticket_id' => $e->ticket_id, 'event_id' => $e->event_id, 'state' => 'outside', 'admit_count' => 0, 'updated_at' => now(),
            ]);
            $state = DB::table('ticket_admissions')->where('ticket_id', $e->ticket_id)->lockForUpdate()->first();
            $isNewest = $state->last_event_at === null || $e->device_scanned_at >= $state->last_event_at;

            if ($admits) {
                $this->detectConflicts($e, $state, $isNewest);
                $update = [
                    'admit_count' => $state->admit_count + 1,
                    'first_admitted_at' => $state->first_admitted_at === null || $e->device_scanned_at < $state->first_admitted_at
                        ? $e->device_scanned_at : $state->first_admitted_at,
                ];
            } else {
                $update = [];
            }
            if ($isNewest) {
                $update += [
                    'state' => $admits ? 'inside' : 'outside',
                    'last_event_at' => $e->device_scanned_at,
                    'last_checkin_id' => $e->id,
                    'last_device_id' => $e->device_id,
                ];
            }
            $update['updated_at'] = now()->format('Y-m-d H:i:s.v');
            DB::table('ticket_admissions')->where('ticket_id', $e->ticket_id)->update($update);
        });
    }

    private function detectConflicts(object $e, object $state, bool $isNewest): void
    {
        // 1) Admitted although the ticket had already been cancelled/revoked.
        $ticket = DB::table('tickets')->leftJoin('ticket_types as tt', 'tt.id', '=', 'tickets.ticket_type_id')
            ->where('tickets.id', $e->ticket_id)->first(['tickets.status', 'tickets.revoked_at', 'tt.reentry_allowed']);
        if ($ticket && $ticket->status !== 'active' && $ticket->revoked_at && $ticket->revoked_at <= $e->device_scanned_at
            && $e->result_code !== ResultCode::OVERRIDE_ADMITTED) {
            $this->raise($e, 'admitted_after_revocation', []);
        }

        // 2) Admitted again while already inside, unless re-entry without exit is allowed.
        $reentryFree = $ticket && $ticket->reentry_allowed !== null ? (bool) $ticket->reentry_allowed : $this->policy($e->event_id) === 'unlimited';
        if ($e->result_code === ResultCode::OVERRIDE_ADMITTED || $reentryFree) {
            return;
        }
        if ($isNewest) {
            if ($state->state === 'inside' && $state->admit_count > 0) {
                $this->raise($e, 'multi_device_admission', array_filter([$state->last_checkin_id]), array_filter([$state->last_device_id]));
            }

            return;
        }
        // A late upload (offline phone): judge it by the scans around its own time, not by the current state,
        // so "admit 10:00, exit 10:05, admit 10:10" arriving out of order raises nothing.
        $around = fn (string $op, string $dir) => DB::table('checkin_events')->where('ticket_id', $e->ticket_id)->where('id', '!=', $e->id)
            ->whereIn('result_code', [...ResultCode::ADMITTING, ResultCode::EXIT_OK])
            ->where('device_scanned_at', $op, $e->device_scanned_at)->orderBy('device_scanned_at', $dir)->first(['id', 'result_code', 'device_id']);
        foreach ([$around('<', 'desc'), $around('>', 'asc')] as $other) {
            if ($other && in_array($other->result_code, ResultCode::ADMITTING, true)) {
                $this->raise($e, 'multi_device_admission', [$other->id], [$other->device_id]);

                return;
            }
        }
    }

    private function raise(object $e, string $type, array $otherCheckins, array $otherDevices = []): void
    {
        $open = AdmissionConflict::where('ticket_id', $e->ticket_id)->where('type', $type)->where('status', 'open')->first();
        $checkins = array_values(array_unique(array_merge($open?->checkin_ids ?? [], $otherCheckins, [$e->id])));
        $devices = array_values(array_unique(array_merge($open?->device_ids ?? [], $otherDevices, [$e->device_id])));
        if ($open) {
            $open->update(['checkin_ids' => $checkins, 'device_ids' => $devices]);
        } else {
            AdmissionConflict::create([
                'event_id' => $e->event_id, 'ticket_id' => $e->ticket_id, 'type' => $type,
                'checkin_ids' => $checkins, 'device_ids' => $devices, 'status' => 'open',
            ]);
        }
    }

    private function policy(string $eventId): string
    {
        return $this->policies[$eventId] ??= (string) Event::whereKey($eventId)->value('reentry_policy');
    }

    /** Rebuild the projection from scratch (php artisan ems:admissions:rebuild). */
    public function rebuild(string $eventId): int
    {
        DB::table('ticket_admissions')->where('event_id', $eventId)->delete();
        $n = 0;
        DB::table('checkin_events')->where('event_id', $eventId)
            ->whereIn('result_code', [...ResultCode::ADMITTING, ResultCode::EXIT_OK])
            ->orderBy('device_scanned_at')->orderBy('id')
            ->chunk(2000, function ($rows) use (&$n) {
                foreach ($rows as $row) {
                    $this->applyWithoutConflicts($row);
                    $n++;
                }
            });

        return $n;
    }

    private function applyWithoutConflicts(object $e): void
    {
        $admits = in_array($e->result_code, ResultCode::ADMITTING, true);
        $state = DB::table('ticket_admissions')->where('ticket_id', $e->ticket_id)->first();
        if (! $state && ! $admits) {
            return;
        }
        if (! $state) {
            DB::table('ticket_admissions')->insert([
                'ticket_id' => $e->ticket_id, 'event_id' => $e->event_id, 'state' => $admits ? 'inside' : 'outside',
                'first_admitted_at' => $admits ? $e->device_scanned_at : null, 'last_event_at' => $e->device_scanned_at,
                'last_checkin_id' => $e->id, 'last_device_id' => $e->device_id, 'admit_count' => $admits ? 1 : 0, 'updated_at' => now(),
            ]);

            return;
        }
        DB::table('ticket_admissions')->where('ticket_id', $e->ticket_id)->update([
            'state' => $admits ? 'inside' : 'outside',
            'first_admitted_at' => $state->first_admitted_at ?? ($admits ? $e->device_scanned_at : null),
            'last_event_at' => $e->device_scanned_at, 'last_checkin_id' => $e->id, 'last_device_id' => $e->device_id,
            'admit_count' => $state->admit_count + ($admits ? 1 : 0), 'updated_at' => now(),
        ]);
    }
}
