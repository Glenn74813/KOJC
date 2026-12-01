<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

/**
 * A gate assigned to a venue (Venues & seating -> Gate assignment): a gate of the master list placed in one
 * of the venue's zones. Its code, name and type come from the master gate. Every event at the venue gets its
 * own copy (EventGate).
 */
class VenueGate extends Model
{
    use Syncable;

    protected $guarded = [];

    public function venue()
    {
        return $this->belongsTo(Venue::class);
    }

    public function gate()
    {
        return $this->belongsTo(Gate::class);
    }

    public function zone()
    {
        return $this->belongsTo(VenueZone::class, 'venue_zone_id');
    }

    public function eventGates()
    {
        return $this->hasMany(EventGate::class);
    }
}
