<?php

namespace App\Actions\Tickets;

use App\Exceptions\CapacityExceeded;
use App\Models\SeatGroup;
use Illuminate\Support\Facades\DB;

/**
 * Seat numbers for numbered zones. Runs inside the ticket's transaction, after SeatGroupCapacity::reserve()
 * has locked the seat group row, so allocations for one zone are serialized. Seats are given out in order
 * after the group's cursor (consecutive for a group registration); seats freed by cancellations are reused
 * only once the end of the zone is reached. unique(tickets.event_id, venue_seat_id) is the final guard.
 */
class SeatAllocator
{
    /** @return array{0: string, 1: string}|null [venue_seat_id, label] or null for free seating */
    public function allocate(SeatGroup $group): ?array
    {
        $group = SeatGroup::whereKey($group->id)->first(['id', 'event_id', 'venue_zone_id', 'numbered', 'seat_cursor']);
        if (! $group->numbered || ! $group->venue_zone_id) {
            return null;
        }
        $seat = $this->next($group, (int) $group->seat_cursor) ?? $this->next($group, 0);
        if (! $seat) {
            throw new CapacityExceeded('No free seat left in this zone.');
        }
        DB::table('seat_groups')->where('id', $group->id)->update(['seat_cursor' => $seat->number]);

        return [$seat->id, $seat->label];
    }

    private function next(SeatGroup $group, int $after): ?object
    {
        return DB::table('venue_seats as s')
            ->where('s.venue_zone_id', $group->venue_zone_id)->where('s.status', 'available')->where('s.number', '>', $after)
            ->whereNotExists(fn ($q) => $q->from('tickets as t')->whereColumn('t.venue_seat_id', 's.id')->where('t.event_id', $group->event_id))
            ->orderBy('s.number')->first(['s.id', 's.number', 's.label']);
    }
}
