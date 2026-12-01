<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class Registration extends Model
{
    use Syncable;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['consent_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    /** The zone the attendee chose when registering. */
    public function seatGroup()
    {
        return $this->belongsTo(SeatGroup::class);
    }

    public function form()
    {
        return $this->belongsTo(RegistrationForm::class, 'form_id');
    }

    public function attendees()
    {
        return $this->hasMany(Attendee::class);
    }

    public function leader()
    {
        return $this->belongsTo(Attendee::class, 'leader_attendee_id');
    }

    public function tickets()
    {
        return $this->hasManyThrough(Ticket::class, Attendee::class);
    }
}
