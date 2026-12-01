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
        return ['allow_walkin' => 'boolean'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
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
     * Gate printed on a new ticket. Every open entry gate of the seat group admits its tickets,
     * so tickets are spread evenly over them (round-robin on the allocation counter) instead
     * of sending everyone to the primary gate. People who register together share one gate.
     */
    public function ticketGate(?string $registrationId = null): ?EventGate
    {
        if ($registrationId) {
            $shared = Ticket::where('seat_group_id', $this->id)->where('status', 'active')->whereNotNull('assigned_gate_id')
                ->whereHas('attendee', fn ($q) => $q->where('registration_id', $registrationId))->value('assigned_gate_id');
            if ($shared && $this->activeAccess()->where('gate_id', $shared)->exists()) {
                return EventGate::find($shared);
            }
        }
        $gates = $this->activeAccess()->with('gate')->get()
            ->filter(fn ($a) => $a->gate && $a->gate->status === 'active' && $a->gate->gate_type !== 'exit')
            ->sortBy(fn ($a) => [$a->is_primary ? 0 : 1, $a->gate->sort_order, $a->gate->gate_code])
            ->pluck('gate')->unique('id')->values();
        if ($gates->isEmpty()) {
            return $this->primaryGate();
        }
        $n = (int) static::whereKey($this->id)->value('allocated_count');

        return $gates[max(0, $n - 1) % $gates->count()];
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }
}
