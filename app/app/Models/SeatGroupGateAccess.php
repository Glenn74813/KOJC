<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SeatGroupGateAccess extends Model
{
    use Syncable;

    protected $table = 'seat_group_gate_access';

    protected $guarded = ['primary_guard'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'effective_from' => 'datetime', 'effective_until' => 'datetime'];
    }

    public function seatGroup()
    {
        return $this->belongsTo(SeatGroup::class);
    }

    public function gate()
    {
        return $this->belongsTo(EventGate::class, 'gate_id');
    }
}
