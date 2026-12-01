<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SeatingPlanGroup extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['allow_walkin' => 'boolean'];
    }

    public function plan()
    {
        return $this->belongsTo(SeatingPlan::class, 'seating_plan_id');
    }

    public function zone()
    {
        return $this->belongsTo(VenueZone::class, 'venue_zone_id');
    }

    public function gates()
    {
        return $this->hasMany(SeatingPlanGroupGate::class);
    }
}
