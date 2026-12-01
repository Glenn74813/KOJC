<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Venue extends Model
{
    use HasFactory, Syncable;

    protected $guarded = [];

    public function zones()
    {
        return $this->hasMany(VenueZone::class);
    }

    public function gates()
    {
        return $this->hasMany(VenueGate::class)->orderBy('sort_order');
    }

    public function seatingPlans()
    {
        return $this->hasMany(SeatingPlan::class);
    }

    public function events()
    {
        return $this->hasMany(Event::class);
    }
}
