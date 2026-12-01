<?php

namespace App\Actions\Setup;

use App\Models\VenueSeat;
use App\Models\VenueZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Seat records of numbered zones: range creation and the zone's seat count. */
class VenueSeats
{
    /** Creates seats from..to (existing numbers are skipped). @return int seats created */
    public function addRange(VenueZone $zone, int $from, int $to): int
    {
        $existing = VenueSeat::where('venue_zone_id', $zone->id)->whereBetween('number', [$from, $to])->pluck('number')->flip();
        $width = max(strlen((string) $to), strlen((string) (int) VenueSeat::where('venue_zone_id', $zone->id)->max('number')));
        $now = now();
        $rows = [];
        $created = 0;
        for ($n = $from; $n <= $to; $n++) {
            if (isset($existing[$n])) {
                continue;
            }
            $rows[] = [
                'id' => strtolower((string) Str::ulid()), 'venue_zone_id' => $zone->id, 'number' => $n,
                'label' => VenueSeat::makeLabel($zone->code, $n, $width), 'status' => 'available',
                'origin' => config('ems.origin'), 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ];
            if (count($rows) === 2000) {
                DB::table('venue_seats')->insert($rows);
                $created += count($rows);
                $rows = [];
            }
        }
        if ($rows) {
            DB::table('venue_seats')->insert($rows);
            $created += count($rows);
        }
        $this->recount($zone);

        return $created;
    }

    /** A numbered zone's seats = its available seat records. */
    public function recount(VenueZone $zone): void
    {
        if ($zone->isNumbered()) {
            $zone->update(['capacity' => $zone->seats()->where('status', 'available')->count()]);
        }
    }

    /** Active tickets of events that are not closed holding these seats: [seat_id => "EVENT: CODE"]. */
    public static function holders(array $seatIds): array
    {
        if (! $seatIds) {
            return [];
        }

        return DB::table('tickets as t')->join('events as e', 'e.id', '=', 't.event_id')
            ->whereIn('t.venue_seat_id', $seatIds)->where('t.status', 'active')->whereNotIn('e.status', ['closed', 'archived'])
            ->get(['t.venue_seat_id', 't.short_code', 'e.name'])
            ->groupBy('venue_seat_id')->map(fn ($rows) => $rows->map(fn ($r) => "{$r->name}: {$r->short_code}")->all())->all();
    }
}
