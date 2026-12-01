<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

/** One numbered seat of a venue zone (zones with seat_numbering = numbered). */
class VenueSeat extends Model
{
    use Syncable;

    protected $guarded = [];

    public function zone()
    {
        return $this->belongsTo(VenueZone::class, 'venue_zone_id');
    }

    /** "GA-01234": the zone code and the number, zero-padded to the given width. */
    public static function makeLabel(string $zoneCode, int $number, int $width): string
    {
        return $zoneCode.'-'.str_pad((string) $number, $width, '0', STR_PAD_LEFT);
    }
}
