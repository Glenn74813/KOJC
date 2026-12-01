<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

/** Reusable seat groups + gate mapping + ticket types for one venue. Copied into an event when chosen. */
class SeatingPlan extends Model
{
    use Syncable;

    protected $guarded = [];

    public function venue()
    {
        return $this->belongsTo(Venue::class);
    }

    public function groups()
    {
        return $this->hasMany(SeatingPlanGroup::class)->orderBy('sort_order');
    }

    public function ticketTypes()
    {
        return $this->hasMany(SeatingPlanTicketType::class);
    }

    public function events()
    {
        return $this->hasMany(Event::class);
    }
}
