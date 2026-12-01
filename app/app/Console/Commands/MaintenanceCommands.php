<?php

namespace App\Console\Commands;

use App\Actions\Checkins\AdmissionProjector;
use App\Actions\Tickets\SeatGroupCapacity;
use App\Models\Event;
use App\Models\SeatGroup;
use Illuminate\Console\Command;

class MaintenanceCommands extends Command
{
    protected $signature = 'ems:maintain {task : reconcile-capacity | rebuild-admissions} {event? : event id or slug (default: all)}';

    protected $description = 'Recount seat-group allocations or rebuild the admissions projection from check-in events.';

    public function handle(SeatGroupCapacity $capacity, AdmissionProjector $projector): int
    {
        $events = $this->argument('event')
            ? Event::where('id', $this->argument('event'))->orWhere('slug', $this->argument('event'))->get()
            : Event::whereNotIn('status', ['archived'])->get();

        foreach ($events as $event) {
            if ($this->argument('task') === 'reconcile-capacity') {
                foreach (SeatGroup::where('event_id', $event->id)->get() as $sg) {
                    $before = $sg->allocated_count;
                    $after = $capacity->reconcile($sg->id);
                    if ($before !== $after) {
                        $this->warn("{$event->slug}/{$sg->code}: allocated_count {$before} -> {$after}");
                    }
                }
            } else {
                $n = $projector->rebuild($event->id);
                $this->info("{$event->slug}: replayed {$n} admission events");
            }
        }

        return self::SUCCESS;
    }
}
