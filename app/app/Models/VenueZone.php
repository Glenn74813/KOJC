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

    public function seats()
    {
        return $this->hasMany(VenueSeat::class);
    }

    public function gates()
    {
        return $this->hasMany(VenueGate::class)->orderBy('sort_order');
    }

    public function isNumbered(): bool
    {
        return $this->seat_numbering === 'numbered';
    }
}
