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
 *   [id, short_code, seat_group_id, ticket_type_id, status, credential_version, name, masked_phone, phone_hash, is_walkin, seat]
 * seat = the seat label in a numbered zone ("GA-01234"), null for free seating.
 * Only the minimum personal data is included (name + masked phone + salted hash).
 */
class TicketFeed
{
    public const COLUMNS = ['id', 'short_code', 'seat_group_id', 'ticket_type_id', 'status', 'credential_version', 'name', 'masked_phone', 'phone_hash', 'is_walkin', 'seat'];

    /** Full download, keyset-paginated by ticket id. */
    public function page(Event $event, ?string $after, int $limit): array
    {
        $rows = $this->baseQuery($event)
            ->when($after, fn ($q) => $q->where('t.id', '>', $after))
            ->orderBy('t.id')
            ->limit($limit)
            ->get();

        return [
            'rows' => $rows->map(fn ($r) => $this->row($event, $r))->all(),
            'next_cursor' => $rows->count() === $limit ? $rows->last()->id : null,
            // The delta cursor to continue from after this full download.
            'max_seq' => (int) DB::table('ticket_status_changes')->where('event_id', $event->id)->max('seq'),
            'columns' => self::COLUMNS,
        ];
    }

    /** Tickets changed since a delta sequence (cancellations, reissues, new tickets, walk-ins). */
    public function changes(Event $event, int $sinceSeq, int $limit = 5000): array
    {
        $changes = DB::table('ticket_status_changes')
            ->where('event_id', $event->id)->where('seq', '>', $sinceSeq)
            ->orderBy('seq')->limit($limit)->get(['seq', 'ticket_id']);

        $ids = $changes->pluck('ticket_id')->unique()->values();
        $rows = $ids->isEmpty() ? collect() : $this->baseQuery($event)->whereIn('t.id', $ids)->get();

        return [
            'rows' => $rows->map(fn ($r) => $this->row($event, $r))->all(),
            'max_seq' => (int) ($changes->last()->seq ?? $sinceSeq),
            'has_more' => $changes->count() === $limit,
            'columns' => self::COLUMNS,
        ];
    }

    /** Admission state from other devices (so a phone knows who is already inside). */
    public function admissions(Event $event, ?string $since): array
    {
        $rows = DB::table('ticket_admissions')
            ->where('event_id', $event->id)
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
            ->where('t.event_id', $event->id)
            ->select('t.id', 't.short_code', 't.seat_group_id', 't.ticket_type_id', 't.status', 't.credential_version',
                't.is_walkin', 't.seat_label', 'a.first_name', 'a.last_name', 'a.phone');
    }

    private function row(Event $event, object $r): array
    {
        $phone = $r->phone ? Crypt::decryptString($r->phone) : null;

        return [
            $r->id, $r->short_code, $r->seat_group_id, $r->ticket_type_id, $r->status, (int) $r->credential_version,
            trim($r->first_name.' '.$r->last_name), PhoneNumber::mask($phone), BlindIndex::scannerPhoneHash($event->id, $phone),
            (bool) $r->is_walkin, $r->seat_label,
        ];
    }
}
