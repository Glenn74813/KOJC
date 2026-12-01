<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    use HasFactory, Syncable;

    public const STATUSES = ['draft', 'registration_open', 'registration_closed', 'live', 'closed', 'archived'];

    public const REENTRY_POLICIES = ['none', 'exit_scan_required', 'unlimited'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'registration_opens_at' => 'datetime',
            'registration_closes_at' => 'datetime',
            'capacity_override' => 'boolean',
        ];
    }

    public function venue()
    {
        return $this->belongsTo(Venue::class);
    }

    public function sessions()
    {
        return $this->hasMany(EventSession::class)->orderBy('starts_at');
    }

    public function gates()
    {
        return $this->hasMany(EventGate::class)->orderBy('sort_order');
    }

    public function seatGroups()
    {
        return $this->hasMany(SeatGroup::class)->orderBy('sort_order');
    }

    public function ticketTypes()
    {
        return $this->hasMany(TicketType::class);
    }

    public function forms()
    {
        return $this->hasMany(RegistrationForm::class);
    }

    public function registrations()
    {
        return $this->hasMany(Registration::class);
    }

    public function attendees()
    {
        return $this->hasMany(Attendee::class);
    }

    public function tickets()
    {
        return $this->hasMany(Ticket::class);
    }

    public function isRegistrationOpen(): bool
    {
        $now = now();

        return $this->status === 'registration_open'
            && ($this->registration_opens_at === null || $this->registration_opens_at <= $now)
            && ($this->registration_closes_at === null || $this->registration_closes_at > $now);
    }

    /** Bump whenever gates, seat groups or gate access change, so devices refetch config. */
    public function bumpConfigVersion(): void
    {
        $this->newQuery()->whereKey($this->id)->increment('config_version');
        $this->refresh();
    }

    public function configuredCapacity(): int
    {
        return (int) $this->seatGroups()->where('status', 'active')->sum('capacity');
    }
}
