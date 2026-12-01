<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SeatingPlanGroupGate extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    public function gate()
    {
        return $this->belongsTo(VenueGate::class, 'venue_gate_id');
    }

    public function group()
    {
        return $this->belongsTo(SeatingPlanGroup::class, 'seating_plan_group_id');
    }
}
