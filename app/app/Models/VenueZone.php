<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class VenueZone extends Model
{
    use Syncable;

    protected $guarded = [];

    public function venue()
    {
        return $this->belongsTo(Venue::class);
    }
}
