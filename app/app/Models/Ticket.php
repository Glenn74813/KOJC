<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    use Syncable;

    public const STATUSES = ['active', 'cancelled', 'refunded', 'voided', 'transferred', 'revoked'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_walkin' => 'boolean',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function attendee()
    {
        return $this->belongsTo(Attendee::class);
    }

    public function ticketType()
    {
        return $this->belongsTo(TicketType::class);
    }

    public function seatGroup()
    {
        return $this->belongsTo(SeatGroup::class);
    }

    public function venueSeat()
    {
        return $this->belongsTo(VenueSeat::class);
    }

    public function assignedGate()
    {
        return $this->belongsTo(EventGate::class, 'assigned_gate_id');
    }

    public function deliveries()
    {
        return $this->hasMany(CredentialDelivery::class);
    }

    public function admission()
    {
        return $this->hasOne(TicketAdmission::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
