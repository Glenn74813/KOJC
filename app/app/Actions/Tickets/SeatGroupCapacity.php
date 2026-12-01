<?php

namespace App\Actions\Tickets;

use App\Exceptions\CapacityExceeded;
use Illuminate\Support\Facades\DB;

/**
 * Transaction-safe capacity. A single conditional UPDATE is atomic in MySQL
 * (row lock), so concurrent requests can never push allocated_count past
 * capacity, even without an explicit SELECT ... FOR UPDATE.
 */
class SeatGroupCapacity
{
    public function reserve(string $seatGroupId, int $count = 1): void
    {
        $affected = DB::update(
            'UPDATE seat_groups SET allocated_count = allocated_count + ?, row_version = row_version + 1, updated_at = ?
             WHERE id = ? AND status = ? AND allocated_count + ? <= capacity',
            [$count, now(), $seatGroupId, 'active', $count]
        );

        if ($affected === 0) {
            throw new CapacityExceeded('This zone is full or off for this event.');
        }
    }

    public function release(string $seatGroupId, int $count = 1): void
    {
        DB::update(
            'UPDATE seat_groups SET allocated_count = GREATEST(allocated_count - ?, 0), row_version = row_version + 1, updated_at = ? WHERE id = ?',
            [$count, now(), $seatGroupId]
        );
    }

    /** Recount from tickets (scheduled job) in case the counter ever drifts. */
    public function reconcile(string $seatGroupId): int
    {
        return DB::transaction(function () use ($seatGroupId) {
            DB::table('seat_groups')->where('id', $seatGroupId)->lockForUpdate()->first();
            $actual = DB::table('tickets')->where('seat_group_id', $seatGroupId)->where('status', 'active')->count();
            DB::table('seat_groups')->where('id', $seatGroupId)->update(['allocated_count' => $actual]);

            return $actual;
        });
    }
}
