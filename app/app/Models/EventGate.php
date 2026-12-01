<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class EventGate extends Model
{
    use Syncable;

    public const TYPES = ['entry', 'exit', 'entry_exit', 'internal_checkpoint'];

    protected $guarded = [];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function zone()
    {
        return $this->belongsTo(VenueZone::class, 'venue_zone_id');
    }

    public function venueGate()
    {
        return $this->belongsTo(VenueGate::class);
    }

    public function access()
    {
        return $this->hasMany(SeatGroupGateAccess::class, 'gate_id');
    }

    public function assignments()
    {
        return $this->hasMany(ScannerDeviceAssignment::class, 'gate_id');
    }

    public function label(): string
    {
        return "{$this->gate_code} – {$this->name}";
    }
}
