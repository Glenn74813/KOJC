<?php

namespace App\Actions\Setup;

use Illuminate\Support\Facades\DB;

/**
 * Seat caps by zone:
 *   venue approved capacity >= sum of its zones' capacities
 *   zone capacity >= sum of the (active) seat groups placed in it, per event
 */
class ZoneCapacity
{
    /** Seats of the venue already given to zones, optionally ignoring one zone. */
    public static function venueAllocated(string $venueId, ?string $exceptZoneId = null): int
    {
        return (int) DB::table('venue_zones')->where('venue_id', $venueId)
            ->when($exceptZoneId, fn ($q) => $q->where('id', '!=', $exceptZoneId))->sum('capacity');
    }

    /** Seats of the zone used by active seat groups of one event, optionally ignoring one seat group. */
    public static function eventUsage(string $zoneId, string $eventId, ?string $exceptSeatGroupId = null): int
    {
        return (int) DB::table('seat_groups')->where('venue_zone_id', $zoneId)->where('event_id', $eventId)->where('status', 'active')
            ->when($exceptSeatGroupId, fn ($q) => $q->where('id', '!=', $exceptSeatGroupId))->sum('capacity');
    }

    /** Highest usage of the zone by any single event (a zone can't shrink below this). */
    public static function maxEventUsage(string $zoneId): int
    {
        return (int) DB::table('seat_groups')->where('venue_zone_id', $zoneId)->where('status', 'active')
            ->groupBy('event_id')->selectRaw('SUM(capacity) as total')->pluck('total')->max();
    }
}
