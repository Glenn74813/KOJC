<?php

use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use App\Models\Attendee;
use App\Models\SeatGroup;
use App\Models\TicketType;
use Illuminate\Support\Facades\DB;
use Tests\Support\Scenario;

/*
 * Real concurrency: forks 6 OS processes, each with its own MySQL connection,
 * all racing to allocate into a seat group with capacity 10.
 */
it('holds capacity under concurrent allocation from many processes', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl not available');
    }
    $s = Scenario::make();
    SeatGroup::whereKey($s->vip->id)->update(['capacity' => 10]);
    $attendees = collect(range(1, 30))->map(fn () => $s->attendee()->id)->all();
    $chunks = array_chunk($attendees, 5);
    DB::disconnect();

    $pids = [];
    foreach ($chunks as $chunk) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            DB::reconnect();
            foreach ($chunk as $attendeeId) {
                try {
                    app(TicketService::class)->issue(Attendee::find($attendeeId), TicketType::find($s->vipType->id), SeatGroup::find($s->vip->id));
                } catch (CapacityExceeded) {
                }
            }
            DB::disconnect();
            posix_kill(getmypid(), SIGKILL); // exit child without running PHPUnit shutdown handlers
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    DB::reconnect();

    expect(DB::table('tickets')->where('seat_group_id', $s->vip->id)->where('status', 'active')->count())->toBe(10)
        ->and((int) DB::table('seat_groups')->where('id', $s->vip->id)->value('allocated_count'))->toBe(10);
});
