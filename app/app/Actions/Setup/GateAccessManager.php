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
 * Seat-group -> gate mapping. Rows are never deleted: ending a mapping sets
 * effective_until, so the full history stays auditable. Every change bumps the
 * event config_version so scanners refetch their signed configuration.
 */
class GateAccessManager
{
    public function __construct(private AuditLogger $audit) {}

    public function grant(
        SeatGroup $group, EventGate $gate, bool $primary, ?CarbonInterface $from = null, ?CarbonInterface $until = null, ?string $reason = null,
    ): SeatGroupGateAccess {
        if ($group->event_id !== $gate->event_id) {
            throw new InvalidArgumentException('Gate and seat group belong to different events.');
        }
        if (! $group->venue_zone_id) {
            throw new InvalidArgumentException("Seat group {$group->name} has no zone yet. Edit it and choose a zone first.");
        }
        // A gate admits one zone only. A free gate from another zone moves to this zone;
        // a gate still used by another zone's seat groups must be released first.
        $moveGate = $gate->venue_zone_id !== $group->venue_zone_id;
        if ($moveGate) {
            $users = self::activeUsers($gate)->filter(fn ($a) => $a->seatGroup->venue_zone_id !== $group->venue_zone_id);
            if ($users->isNotEmpty()) {
                $names = $users->map(fn ($a) => $a->seatGroup->name)->unique()->implode(', ');
                throw new InvalidArgumentException("Gate {$gate->gate_code} is used by {$names} (another zone). Remove it there first (× on that seat group's gate), then add it here.");
            }
        }
        if ($until && $from && $until <= $from) {
            throw new InvalidArgumentException('End must be after start.');
        }
        $temporary = $until !== null;
        if ($temporary && ! $reason) {
            throw new InvalidArgumentException('A reason is required for temporary reassignments.');
        }

        return DB::transaction(function () use ($group, $gate, $primary, $from, $until, $reason, $temporary, $moveGate) {
            if ($moveGate) {
                $fromZone = $gate->venue_zone_id;
                $gate->update(['venue_zone_id' => $group->venue_zone_id]);
                $this->audit->log('gate.zone_moved', $gate, ['venue_zone_id' => $fromZone], ['venue_zone_id' => $group->venue_zone_id],
                    "Mapped to seat group {$group->code}", $group->event_id);
            }
            if ($primary && ! $temporary) {
                // Replace the current permanent primary gate.
                SeatGroupGateAccess::where('seat_group_id', $group->id)->where('is_primary', true)->whereNull('effective_until')
                    ->update(['effective_until' => now()]);
            }
            $access = SeatGroupGateAccess::create([
                'seat_group_id' => $group->id,
                'gate_id' => $gate->id,
                'is_primary' => $primary,
                'effective_from' => $from,
                'effective_until' => $until,
                'reason' => $reason,
                'authorized_by' => auth()->id(),
                'created_by' => auth()->id(),
            ]);
            if ($primary && ! $temporary) {
                $group->tickets()->where('status', 'active')->update(['assigned_gate_id' => $gate->id]);
            }
            $this->changed($group->event, $temporary ? 'gate_access.temporary_reassignment' : 'gate_access.granted', $access, [
                'seat_group' => $group->code, 'gate' => $gate->gate_code, 'primary' => $primary,
                'from' => $from?->toIso8601String(), 'until' => $until?->toIso8601String(),
            ], $reason);

            return $access;
        });
    }

    /** Mappings of a gate that are in force now or later (open-ended or ending in the future). */
    public static function activeUsers(EventGate $gate)
    {
        return SeatGroupGateAccess::with('seatGroup:id,name,code,venue_zone_id')->where('gate_id', $gate->id)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', now()))->get();
    }

    public function end(SeatGroupGateAccess $access, ?string $reason = null): void
    {
        $access->update(['effective_until' => now()]);
        $access->load('seatGroup.event', 'gate');
        $this->changed($access->seatGroup->event, 'gate_access.ended', $access, [
            'seat_group' => $access->seatGroup->code, 'gate' => $access->gate->gate_code,
        ], $reason);
    }

    private function changed(Event $event, string $action, SeatGroupGateAccess $access, array $details, ?string $reason): void
    {
        $event->bumpConfigVersion();
        $this->audit->log($action, $access, [], $details, $reason, $event->id);
    }
}
