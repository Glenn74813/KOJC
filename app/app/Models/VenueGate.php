<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

/** A physical entrance of a venue. Every event at the venue gets its own copy (EventGate). */
class VenueGate extends Model
{
    use Syncable;

    protected $guarded = [];

    public function venue()
    {
        return $this->belongsTo(Venue::class);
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
