<?php

namespace Tests\Support;

use App\Actions\Setup\EventSeating;
use App\Actions\Setup\VenueSeats;
use App\Actions\Tickets\TicketService;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\Gate;
use App\Models\Registration;
use App\Models\RegistrationForm;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\VenueGate;
use App\Models\VenueZone;
use App\Services\Credentials\KeyStore;
use App\Support\Permissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;

/**
 * A small, realistic event used across tests. Zones and gates are set on the venue; the event's seating
 * (one seat group per zone, gate access, REG / WALKIN types) comes from EventSeating, as in the app:
 *   Zone VIP (5 seats):     gate G1
 *   Zone UB  (300 seats):   gate G2
 *   Zone GA  (1,000 seats): gates G3 (primary), G4, exit X1; walk-ins
 * All three are free seating; tests that need numbered seats switch a zone with numbered().
 */
class Scenario
{
    public Event $event;

    public VenueZone $vipZone;

    /** the GA zone */
    public VenueZone $mainZone;

    public VenueZone $ubZone;

    public EventGate $g1;

    public EventGate $g2;

    public EventGate $g3;

    public EventGate $g4;

    public EventGate $exit;

    public SeatGroup $vip;

    public SeatGroup $ub;

    public SeatGroup $ga;

    public TicketType $regular;

    public TicketType $vipType;

    public TicketType $walkin;

    public RegistrationForm $form;

    public static function make(array $event = [], bool $keys = true): self
    {
        (new RolesAndPermissionsSeeder)->run();
        if ($keys) {
            self::keys();
        }
        $s = new self;
        $s->event = Event::factory()->create($event);
        $venue = $s->event->venue;
        $s->vipZone = $venue->zones()->create(['code' => 'VIP', 'name' => 'VIP', 'capacity' => 5])->fresh();
        $s->ubZone = $venue->zones()->create(['code' => 'UB', 'name' => 'Upper Box', 'capacity' => 300])->fresh();
        $s->mainZone = $venue->zones()->create(['code' => 'GA', 'name' => 'General Admission', 'capacity' => 1000])->fresh();
        $venue->update(['approved_capacity' => max($venue->approved_capacity, 1305)]);
        foreach ([['G1', $s->vipZone, 'entry', 1], ['G2', $s->ubZone, 'entry', 2], ['G3', $s->mainZone, 'entry', 3], ['G4', $s->mainZone, 'entry', 4], ['X1', $s->mainZone, 'exit', 5]] as [$code, $zone, $type, $order]) {
            $master = Gate::firstOrCreate(['code' => $code], ['name' => "Gate {$code}", 'gate_type' => $type, 'sort_order' => $order]);
            VenueGate::create(['venue_id' => $venue->id, 'gate_id' => $master->id, 'venue_zone_id' => $zone->id, 'gate_code' => $code, 'name' => "Gate {$code}", 'gate_type' => $type, 'sort_order' => $order]);
        }
        app(EventSeating::class)->sync($s->event);
        SeatGroup::where('event_id', $s->event->id)->where('code', 'GA')->update(['allow_walkin' => true]);
        app(EventSeating::class)->sync($s->event);
        $s->refreshSeating();
        $gate = fn ($code) => EventGate::where('event_id', $s->event->id)->where('gate_code', $code)->firstOrFail();
        [$s->g1, $s->g2, $s->g3, $s->g4, $s->exit] = [$gate('G1'), $gate('G2'), $gate('G3'), $gate('G4'), $gate('X1')];
        $s->regular = TicketType::where('event_id', $s->event->id)->where('code', 'REG')->firstOrFail();
        $s->walkin = TicketType::where('event_id', $s->event->id)->where('is_walkin', true)->firstOrFail();
        $s->vipType = TicketType::create(['event_id' => $s->event->id, 'code' => 'VIP', 'name' => 'VIP', 'default_seat_group_id' => $s->vip->id]);
        $s->form = RegistrationForm::create([
            'event_id' => $s->event->id, 'seat_group_id' => $s->ga->id, 'name' => 'Main', 'consent_text' => 'I agree.',
            'max_group_size' => 10, 'waitlist_enabled' => true,
        ]);

        return $s;
    }

    /** Reload the seat group models after the venue or EventSeating changed them. */
    public function refreshSeating(): self
    {
        $group = fn ($code) => SeatGroup::where('event_id', $this->event->id)->where('code', $code)->firstOrFail();
        [$this->vip, $this->ub, $this->ga] = [$group('VIP'), $group('UB'), $group('GA')];

        return $this;
    }

    /** Make a zone numbered with seats 1..its seats (as Configuration -> Zones does). */
    public function numbered(VenueZone $zone): self
    {
        $seats = $zone->capacity;
        $zone->update(['seat_numbering' => 'numbered', 'capacity' => 0]);
        app(VenueSeats::class)->addRange($zone->fresh(), 1, $seats);
        app(EventSeating::class)->sync($this->event);

        return $this->refreshSeating();
    }

    public static function keys(): void
    {
        $dir = storage_path('framework/testing/keys-'.getmypid());
        config(['ems.keys_path' => $dir]);
        $ks = app(KeyStore::class);
        foreach (['ticket', 'walkin', 'bundle'] as $purpose) {
            if (! $ks->canSign($purpose)) {
                $ks->generate($purpose);
            }
        }
    }

    public static function admin(): User
    {
        (new RolesAndPermissionsSeeder)->run();
        $u = User::factory()->create();
        $u->assignRole(Permissions::SUPER_ADMIN);

        return $u;
    }

    public static function userWithRole(string $role): User
    {
        (new RolesAndPermissionsSeeder)->run();
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u;
    }

    public function attendee(array $attrs = []): Attendee
    {
        $registration = Registration::create([
            'event_id' => $this->event->id, 'reference_code' => strtoupper(Str::random(8)), 'status' => 'approved',
        ]);

        return Attendee::factory()->create(['event_id' => $this->event->id, 'registration_id' => $registration->id] + $attrs);
    }

    public function ticket(?SeatGroup $sg = null, ?TicketType $type = null, array $attendee = []): Ticket
    {
        return app(TicketService::class)->issue($this->attendee($attendee), $type ?? $this->regular, $sg ?? $this->ga);
    }
}
