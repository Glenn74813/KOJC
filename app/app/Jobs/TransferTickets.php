<?php

namespace App\Jobs;

use App\Actions\Tickets\TicketTransfers;
use App\Exceptions\CapacityExceeded;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use InvalidArgumentException;

/** Large ticket moves / gate changes (whole zones) run here instead of in the web request. */
class TransferTickets implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    /** @param  array<int, string>  $ticketIds */
    public function __construct(public string $kind, public array $ticketIds, public string $targetId, public string $reason, public bool $notify, public ?string $userId) {}

    public function handle(TicketTransfers $transfers, AuditLogger $audit): void
    {
        if ($this->userId && ($user = User::find($this->userId))) {
            auth()->setUser($user); // audit entries name the staff member who started it
        }
        try {
            $n = $this->kind === 'gate'
                ? $transfers->setGate(collect($this->ticketIds), EventGate::findOrFail($this->targetId), $this->reason, $this->notify)
                : $transfers->move(collect($this->ticketIds), SeatGroup::findOrFail($this->targetId), $this->reason, $this->notify);
            $audit->log('tickets.bulk_'.$this->kind.'_done', null, [], ['tickets' => $n]);
        } catch (CapacityExceeded|InvalidArgumentException $e) {
            $audit->log('tickets.bulk_'.$this->kind.'_failed', null, [], ['error' => $e->getMessage()]);
        }
    }
}
