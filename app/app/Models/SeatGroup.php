<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SeatGroup extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['allow_walkin' => 'boolean', 'allow_online' => 'boolean', 'follows_zone' => 'boolean', 'numbered' => 'boolean'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function zone()
    {
        return $this->belongsTo(VenueZone::class, 'venue_zone_id');
    }

    public function access()
    {
        return $this->hasMany(SeatGroupGateAccess::class);
    }

    /** Access rows in force at the given moment. */
    public function activeAccess(?\DateTimeInterface $at = null)
    {
        $at ??= now();

        return $this->access()
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $at))
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>', $at));
    }

    public function primaryGate(): ?EventGate
    {
        $row = $this->activeAccess()->where('is_primary', true)->orderByDesc('effective_from')->first();

        return $row?->gate;
    }

    /**
     * Gate printed on a new ticket (never an exit or checkpoint). Every open entry gate of the seat group admits its tickets,
     * so tickets are spread evenly over them (round-robin on the allocation counter) instead
     * of sending everyone to the primary gate. People who register together share one gate.
     */
    public function ticketGate(?string $registrationId = null, ?string $excludeTicketId = null, ?int $slot = null): ?EventGate
    {
        // The zone's own open entry gates; temporary (emergency) access is never printed on a ticket.
        $gates = $this->activeAccess()->whereNull('effective_until')->with('gate')->get()
            ->filter(fn ($a) => $a->gate && $a->gate->status === 'active' && in_array($a->gate->gate_type, ['entry', 'entry_exit'], true))
            ->sortBy(fn ($a) => [$a->is_primary ? 0 : 1, $a->gate->sort_order, $a->gate->gate_code])
            ->pluck('gate')->unique('id')->values();
        if ($gates->isEmpty()) {
            return null;
        }
        if ($registrationId) {
            $shared = Ticket::where('seat_group_id', $this->id)->where('status', 'active')->whereNotNull('assigned_gate_id')
                ->when($excludeTicketId, fn ($q) => $q->whereKeyNot($excludeTicketId))
                ->whereHas('attendee', fn ($q) => $q->where('registration_id', $registrationId))->value('assigned_gate_id');
            if ($shared && ($gate = $gates->firstWhere('id', $shared))) {
                return $gate;
            }
        }
        $n = $slot ?? (int) static::whereKey($this->id)->value('allocated_count');

        return $gates[max(0, $n - 1) % $gates->count()];
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }
}
