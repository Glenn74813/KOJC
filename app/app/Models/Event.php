<?php

namespace App\Models;

use App\Actions\Setup\EventSeating;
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

    public function formTemplate()
    {
        return $this->belongsTo(FormTemplate::class);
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

    /**
     * Why online registration is not working right now (empty = it works).
     * Shown to staff on the event overview; the public page shows a friendly summary.
     *
     * @return list<string>
     */
    public function registrationProblems(): array
    {
        $tz = config('ems.display_timezone');
        $problems = [];
        if ($this->status !== 'registration_open') {
            $problems[] = 'Status is "'.str_replace('_', ' ', $this->status).'". Set it to "registration open".';
        }
        if ($this->registration_opens_at && $this->registration_opens_at->isFuture()) {
            $problems[] = 'Registration opens '.$this->registration_opens_at->timezone($tz)->format('M j, Y g:i A').'.';
        }
        if ($this->registration_closes_at && $this->registration_closes_at->isPast()) {
            $problems[] = 'Registration closed '.$this->registration_closes_at->timezone($tz)->format('M j, Y g:i A').'.';
        }
        $form = $this->forms()->where('status', 'active')->first();
        if (! $form) {
            $problems[] = 'The registration form is closed or missing (Registration form tab).';
        }
        if (! $this->onlineSeatGroups()->exists()) {
            $problems[] = $this->seatGroups()->where('status', 'active')->exists()
                ? 'No zone is open for online registration (Seating tab → Online registration).'
                : 'No zone is on for this event (Seating tab).';
        }

        return $problems;
    }

    /** Public URL of the poster (changes with every upload, so it can be cached forever), or null. */
    public function posterUrl(): ?string
    {
        return $this->poster_path ? route('public.poster', $this->slug).'?v='.substr(md5($this->poster_path), 0, 10) : null;
    }

    /** Bump whenever gates, seat groups or gate access change, so devices refetch config. */
    public function bumpConfigVersion(): void
    {
        $this->newQuery()->whereKey($this->id)->increment('config_version');
        $this->refresh();
    }

    /** The hidden ticket type registrations are issued as (EventSeating keeps a REG type on every event). */
    public function registrationTicketType(): ?TicketType
    {
        $find = fn () => $this->ticketTypes()->where('is_walkin', false)->orderByRaw("code = 'REG' DESC")->orderBy('created_at')->first();

        return $find() ?? (app(EventSeating::class)->sync($this) ? $find() : null);
    }

    /** Zones attendees can choose when registering online (on for this event and open online). */
    public function onlineSeatGroups()
    {
        return $this->seatGroups()->where('status', 'active')->where('allow_online', true)->orderBy('sort_order');
    }

    /** The default zone when none was chosen (staff registrations, old links): the biggest online zone, else the biggest that is on. */
    public function registrationSeatGroup(): ?SeatGroup
    {
        // reorder(): the relation sorts by sort_order first, which would win over the size order
        return $this->seatGroups()->reorder()->where('status', 'active')->orderByDesc('allow_online')->orderByDesc('capacity')->orderBy('sort_order')->first();
    }

    public function configuredCapacity(): int
    {
        return (int) $this->seatGroups()->where('status', 'active')->sum('capacity');
    }
}
