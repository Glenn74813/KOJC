<?php

namespace App\Actions\Setup;

use App\Models\Event;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
use App\Services\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Emergency gate changes: for a time window, let a zone's tickets in through a gate of another zone
 * (or keep one of its own gates as a temporary extra). Permanent access is derived from the venue by
 * EventSeating. Rows are never deleted: ending sets effective_until, so the history stays auditable.
 * Every change bumps the event config version so scanners refetch their signed configuration.
 */
class GateAccessManager
{
    public function __construct(private AuditLogger $audit) {}

    public function grantEmergency(SeatGroup $group, EventGate $gate, CarbonInterface $from, CarbonInterface $until, string $reason): SeatGroupGateAccess
    {
        if ($group->event_id !== $gate->event_id) {
            throw new InvalidArgumentException('Gate and zone belong to different events.');
        }
        if ($gate->gate_type === 'exit') {
            throw new InvalidArgumentException("Gate {$gate->gate_code} is exit-only.");
        }
        if ($until <= $from) {
            throw new InvalidArgumentException('The end must be after the start.');
        }
        if ($until->isPast()) {
            throw new InvalidArgumentException('The end is already in the past.');
        }
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required.');
        }

        return DB::transaction(function () use ($group, $gate, $from, $until, $reason) {
            $access = SeatGroupGateAccess::create([
                'seat_group_id' => $group->id, 'gate_id' => $gate->id, 'is_primary' => false,
                'effective_from' => $from, 'effective_until' => $until, 'reason' => $reason,
                'authorized_by' => auth()->id(), 'created_by' => auth()->id(),
            ]);
            $this->changed($group->event, 'gate_access.temporary_reassignment', $access, [
                'zone' => $group->code, 'gate' => $gate->gate_code, 'from' => $from->toIso8601String(), 'until' => $until->toIso8601String(),
            ], $reason);

            return $access;
        });
    }

    public function end(SeatGroupGateAccess $access, ?string $reason = null): void
    {
        $access->update(['effective_until' => now()]);
        $access->load('seatGroup.event', 'gate');
        $this->changed($access->seatGroup->event, 'gate_access.ended', $access, [
            'zone' => $access->seatGroup->code, 'gate' => $access->gate->gate_code,
        ], $reason);
    }

    private function changed(Event $event, string $action, SeatGroupGateAccess $access, array $details, ?string $reason): void
    {
        $event->bumpConfigVersion();
        $this->audit->log($action, $access, [], $details, $reason, $event->id);
    }
}
