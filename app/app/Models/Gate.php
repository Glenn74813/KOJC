<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

/** A gate of the master list (Configuration -> Gates). Venues assign gates from this list to their zones. */
class Gate extends Model
{
    use Syncable;

    protected $guarded = [];

    public function assignments()
    {
        return $this->hasMany(VenueGate::class);
    }
}
