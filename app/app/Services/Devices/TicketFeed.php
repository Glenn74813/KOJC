<?php

namespace App\Services\Devices;

use App\Models\Event;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Compact ticket rows for scanners. Each row is an array (not an object) to
 * keep 100k-ticket downloads small:
 *   [id, short_code, seat_group_id, ticket_type_id, status, credential_version, name, masked_phone, phone_hash, is_walkin, seat,
 *    group_id, group_leader]
 * seat = the seat label in a numbered zone ("GA-01234"), null for free seating.
 * group_id = the registration, for group registrations only (one QR admits the group); group_leader = holds that QR.
 * Only the minimum personal data is included (name + masked phone + salted hash).
 */
class TicketFeed
{
    /** Longest a transaction writing ticket changes is expected to stay open. */
    public const SETTLE_SECONDS = 120;

    public const COLUMNS = ['id', 'short_code', 'seat_group_id', 'ticket_type_id', 'status', 'credential_version', 'name', 'masked_phone', 'phone_hash', 'is_walkin', 'seat', 'group_id', 'group_leader'];

    /** Full download, keyset-paginated by ticket id. */
    public function page(Event $event, ?string $after, int $limit): array
    {
        // Read before the rows, so a change saved in between is fetched again by the deltas, not lost.
        $maxSeq = $this->settledSeq($event);
        $rows = $this->baseQuery($event)
            ->when($after, fn ($q) => $q->where('t.id', '>', $after))
            ->orderBy('t.id')
            ->limit($limit)
            ->get();

        return [
            'rows' => $rows->map(fn ($r) => $this->row($event, $r))->all(),
            'next_cursor' => $rows->count() === $limit ? $rows->last()->id : null,
            // The delta cursor to continue from after this full download.
            'max_seq' => $maxSeq,
            'columns' => self::COLUMNS,
        ];
    }

    /** Tickets changed since a delta sequence (cancellations, reissues, new tickets, walk-ins). */
    public function changes(Event $event, int $sinceSeq, int $limit = 5000): array
    {
        $changes = DB::table('ticket_status_changes')
            ->where('event_id', $event->id)->where('seq', '>', $sinceSeq)
            ->orderBy('seq')->limit($limit)->get(['seq', 'ticket_id', 'changed_at']);

        $ids = $changes->pluck('ticket_id')->unique()->values();
        $rows = $ids->isEmpty() ? collect() : $this->baseQuery($event)->whereIn('t.id', $ids)->get();

        // Sequence numbers are taken when a change is written, not when its transaction commits, so a change with a
        // lower number can still appear after a higher one was sent. The cursor only moves past changes older than
        // SETTLE_SECONDS; newer ones are sent again next time (rows are the ticket's current state, so repeats are harmless).
        $settled = now()->subSeconds(self::SETTLE_SECONDS);
        $cursor = $sinceSeq;
        foreach ($changes as $c) {
            if (Carbon::parse($c->changed_at)->greaterThan($settled)) {
                break;
            }
            $cursor = (int) $c->seq;
        }

        return [
            'rows' => $rows->map(fn ($r) => $this->row($event, $r))->all(),
            'max_seq' => $cursor,
            'has_more' => $changes->count() === $limit && $cursor > $sinceSeq,
            'columns' => self::COLUMNS,
        ];
    }

    /** Highest delta sequence a phone may continue from: just before the oldest change of the last SETTLE_SECONDS. */
    private function settledSeq(Event $event): int
    {
        $recent = DB::table('ticket_status_changes')->where('event_id', $event->id)
            ->where('changed_at', '>', now()->subSeconds(self::SETTLE_SECONDS))->min('seq');

        return $recent !== null
            ? (int) $recent - 1
            : (int) DB::table('ticket_status_changes')->where('event_id', $event->id)->max('seq');
    }

    /** Admission state from other devices (so a phone knows who is already inside). */
    public function admissions(Event $event, ?string $since): array
    {
        $rows = DB::table('ticket_admissions')
            ->where('event_id', $event->id)
            ->where('admit_count', '>', 0) // an exit scan alone is not an admission
            ->when($since, fn ($q) => $q->where('updated_at', '>=', Carbon::parse($since)->subSeconds(2)))
            ->orderBy('updated_at')
            ->limit(20000)
            ->get(['ticket_id', 'state', 'last_device_id', 'last_event_at', 'updated_at']);

        return [
            'rows' => $rows->map(fn ($r) => [$r->ticket_id, $r->state, $r->last_device_id, $r->last_event_at])->all(),
            'cursor' => $rows->last()?->updated_at ?? $since,
        ];
    }

    private function baseQuery(Event $event)
    {
        return DB::table('tickets as t')
            ->join('attendees as a', 'a.id', '=', 't.attendee_id')
            ->leftJoin('registrations as r', 'r.id', '=', 'a.registration_id')
            ->where('t.event_id', $event->id)
            ->select('t.id', 't.short_code', 't.seat_group_id', 't.ticket_type_id', 't.status', 't.credential_version',
                't.is_walkin', 't.seat_label', 'a.id as attendee_id', 'a.first_name', 'a.last_name', 'a.phone',
                'r.id as registration_id', 'r.type as registration_type', 'r.leader_attendee_id');
    }

    private function row(Event $event, object $r): array
    {
        $phone = $r->phone ? Crypt::decryptString($r->phone) : null;

        return [
            $r->id, $r->short_code, $r->seat_group_id, $r->ticket_type_id, $r->status, (int) $r->credential_version,
            trim($r->first_name.' '.$r->last_name), PhoneNumber::mask($phone), BlindIndex::scannerPhoneHash($event->id, $phone),
            (bool) $r->is_walkin, $r->seat_label,
            $r->registration_type === 'group' ? $r->registration_id : null,
            $r->registration_type === 'group' && $r->attendee_id === $r->leader_attendee_id,
        ];
    }
}
