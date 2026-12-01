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

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }
}
