<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** Pushed to the live dashboard (Reverb) after each upload batch. */
class CheckinsRecorded implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public string $eventId, public array $summary) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("events.{$this->eventId}.live")];
    }

    public function broadcastAs(): string
    {
        return 'checkins.recorded';
    }
}
