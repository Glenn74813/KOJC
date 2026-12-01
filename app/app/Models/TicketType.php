<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class TicketType extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_walkin' => 'boolean', 'reentry_allowed' => 'boolean', 'valid_from' => 'datetime', 'valid_until' => 'datetime'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function defaultSeatGroup()
    {
        return $this->belongsTo(SeatGroup::class, 'default_seat_group_id');
    }
}
