<?php

namespace Tests\Support;

use App\Actions\Tickets\TicketService;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\Registration;
use App\Models\RegistrationForm;
use App\Models\SeatGroup;
use App\Models\SeatGroupGateAccess;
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
 * A small, realistic event used across tests:
 *   Zone VIPZ (10 seats):    gate G1;            seat group VIP (cap 5) -> G1
 *   Zone MAIN (1,300 seats): gates G2, G3, X1;   seat groups UB (cap 300) -> G2,
 *                                                GA (cap 1000) -> G3 primary + G2 alternate, walk-ins
 */
class Scenario
{
    public Event $event;

    public VenueZone $vipZone;

    public VenueZone $mainZone;

    public EventGate $g1;

    public EventGate $g2;

    public EventGate $g3;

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
        $s->vipZone = $venue->zones()->create(['code' => 'VIPZ', 'name' => 'VIP zone', 'capacity' => 10]);
        $s->mainZone = $venue->zones()->create(['code' => 'MAIN', 'name' => 'Main bowl', 'capacity' => 1300]);
        // Gates belong to the venue; the event uses linked copies (like the real app).
        $gate = function ($code, $zone, $type = 'entry', $order = 0) use ($s, $venue) {
            $vg = VenueGate::create(['venue_id' => $venue->id, 'venue_zone_id' => $zone->id, 'gate_code' => $code, 'name' => "Gate {$code}",
                'gate_type' => $type, 'sort_order' => $order]);

            return EventGate::create([
                'event_id' => $s->event->id, 'venue_gate_id' => $vg->id, 'gate_code' => $code, 'name' => "Gate {$code}", 'gate_type' => $type,
                'sort_order' => $order, 'venue_zone_id' => $zone->id,
            ]);
        };
        $s->g1 = $gate('G1', $s->vipZone, 'entry', 1);
        $s->g2 = $gate('G2', $s->mainZone, 'entry', 2);
        $s->g3 = $gate('G3', $s->mainZone, 'entry', 3);
        $s->exit = $gate('X1', $s->mainZone, 'exit', 4);
        $group = fn ($code, $name, $cap, $zone, $walkin = false) => SeatGroup::create([
            'event_id' => $s->event->id, 'code' => $code, 'name' => $name, 'capacity' => $cap, 'allow_walkin' => $walkin, 'venue_zone_id' => $zone->id,
        ]);
        $s->vip = $group('VIP', 'VIP', 5, $s->vipZone);
        $s->ub = $group('UB', 'Upper Box', 300, $s->mainZone);
        $s->ga = $group('GA', 'General Admission', 1000, $s->mainZone, true);
        $access = fn ($sg, $g, $primary) => SeatGroupGateAccess::create(['seat_group_id' => $sg->id, 'gate_id' => $g->id, 'is_primary' => $primary]);
        $access($s->vip, $s->g1, true);
        $access($s->ub, $s->g2, true);
        $access($s->ga, $s->g3, true);
        $access($s->ga, $s->g2, false);

        $s->regular = TicketType::create(['event_id' => $s->event->id, 'code' => 'REG', 'name' => 'Regular', 'default_seat_group_id' => $s->ga->id]);
        $s->vipType = TicketType::create(['event_id' => $s->event->id, 'code' => 'VIP', 'name' => 'VIP', 'default_seat_group_id' => $s->vip->id]);
        $s->walkin = TicketType::create(['event_id' => $s->event->id, 'code' => 'WALKIN', 'name' => 'Walk-in', 'is_walkin' => true, 'default_seat_group_id' => $s->ga->id]);
        $s->form = RegistrationForm::create([
            'event_id' => $s->event->id, 'ticket_type_id' => $s->regular->id, 'name' => 'Main', 'consent_text' => 'I agree.',
            'max_group_size' => 10, 'waitlist_enabled' => true,
        ]);

        return $s;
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
