<?php

namespace App\Actions\Setup;

use Illuminate\Support\Facades\DB;

/**
 * Seat caps by zone:
 *   venue approved capacity >= sum of its zones' seats
 *   a zone (and an event's seats in it) can't drop below the tickets already issued in it
 */
class ZoneCapacity
{
    /** Seats of the venue already given to zones, optionally ignoring one zone. */
    public static function venueAllocated(string $venueId, ?string $exceptZoneId = null): int
    {
        return (int) DB::table('venue_zones')->where('venue_id', $venueId)
            ->when($exceptZoneId, fn ($q) => $q->where('id', '!=', $exceptZoneId))->sum('capacity');
    }

    /** Most tickets any open event holds in the zone (the zone can't shrink below this). */
    public static function maxIssued(string $zoneId): int
    {
        return (int) DB::table('seat_groups as g')->join('events as e', 'e.id', '=', 'g.event_id')
            ->where('g.venue_zone_id', $zoneId)->whereNotIn('e.status', ['closed', 'archived'])->max('g.allocated_count');
    }

    /** Most seats any open event uses in the zone (shown on the Zones tab). */
    public static function maxEventSeats(string $zoneId): int
    {
        return (int) DB::table('seat_groups as g')->join('events as e', 'e.id', '=', 'g.event_id')
            ->where('g.venue_zone_id', $zoneId)->where('g.status', 'active')->whereNotIn('e.status', ['closed', 'archived'])->max('g.capacity');
    }
}
