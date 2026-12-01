<?php

namespace Database\Seeders;

use App\Actions\Setup\EventSeating;
use App\Actions\Setup\FormTemplateApplier;
use App\Actions\Setup\VenueSeats;
use App\Models\Event;
use App\Models\FormTemplate;
use App\Models\Gate;
use App\Models\SeatGroup;
use App\Models\TicketType;
use App\Models\User;
use App\Models\Venue;
use App\Services\Credentials\KeyStore;
use App\Services\Credentials\QrCodec;
use App\Services\Devices\ConfigBundleBuilder;
use App\Support\BlindIndex;
use App\Support\Codes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demo / load-test data: one event at the 75,000-seat arena with 4 zones (GA, VIP and UBX with numbered seats,
 * LB free seating), 12 gates and DEMO_ATTENDEES (default 100,000) attendees with signed tickets and seats.
 *
 *   php artisan db:seed --class=DemoSeeder
 *   DEMO_ATTENDEES=5000 php artisan db:seed --class=DemoSeeder   (quick)
 *
 * Uses bulk inserts (not factories) so 100k rows take about a minute.
 *
 * Capacity is respected: with the real 75,000-seat plan, attendees beyond capacity
 * are created as WAITLISTED registrations without tickets. For scanner/download
 * load tests set DEMO_LOADTEST=1: seat-group capacities are scaled up so every
 * attendee gets a ticket, with an authorized capacity override recorded on the event.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DatabaseSeeder::class);
        $keys = app(KeyStore::class);
        foreach (['ticket', 'walkin', 'bundle'] as $purpose) {
            if (! $keys->canSign($purpose)) {
                $keys->generate($purpose);
            }
        }

        $total = (int) env('DEMO_ATTENDEES', 100000);
        $loadTest = (bool) env('DEMO_LOADTEST', false);
        $scale = $loadTest ? max(1, $total / 75000) : 1;

        // Zones and their seats (sum = venue approved capacity). Load tests use a separate, scaled venue.
        $venue = Venue::firstOrCreate(
            ['name' => $loadTest ? 'Load-test Arena' : 'KOJC King Dome Arena'],
            ['address' => 'Davao City', 'approved_capacity' => (int) ceil(75000 * $scale)],
        );
        $zones = collect([
            'VIP' => ['VIP Section', 500, 'numbered'],
            'UBX' => ['Upper Box', 300, 'numbered'],
            'LB' => ['Lower Box', 30000, 'free'],
            'GA' => ['General Admission', 44200, 'numbered'],
        ])->map(function ($z, $code) use ($venue, $scale) {
            $seats = (int) floor($z[1] * $scale);
            $zone = $venue->zones()->updateOrCreate(['code' => $code], ['name' => $z[0], 'seat_numbering' => $z[2], 'capacity' => $z[2] === 'numbered' ? 0 : $seats]);
            if ($z[2] === 'numbered') {
                app(VenueSeats::class)->addRange($zone, 1, $seats); // seats GA-00001 … (Configuration -> Venues & seating -> Seats)
            }

            return $zone->fresh();
        });

        // Gates belong to the venue (Configuration -> Venues & seating -> Gates); each admits one zone.
        $gateZone = fn (int $i) => match (true) {
            $i === 1 => 'VIP', $i === 2 => 'UBX', $i <= 6 => 'LB', default => 'GA'
        };
        // The gate list (Configuration -> Gates), then this venue's gate assignment.
        $assign = function (string $code, string $name, string $type, int $order, string $zone) use ($venue, $zones) {
            $gate = Gate::updateOrCreate(['code' => $code], ['name' => $name, 'gate_type' => $type, 'sort_order' => $order]);
            $venue->gates()->updateOrCreate(['gate_code' => $code], ['gate_id' => $gate->id, 'name' => $name, 'gate_type' => $type, 'sort_order' => $order, 'venue_zone_id' => $zones[$zone]->id]);
        };
        foreach (range(1, 10) as $i) {
            $assign("G{$i}", "Gate {$i}", 'entry', $i, $gateZone($i));
        }
        $assign('X1', 'Main exit', 'exit', 11, 'GA');
        $assign('C1', 'VIP lounge checkpoint', 'internal_checkpoint', 12, 'VIP');

        // A reusable registration form (Configuration -> Registration forms).
        $formTemplate = FormTemplate::firstOrCreate(['name' => 'Standard registration'], [
            'max_group_size' => 10, 'consent_text' => 'I consent to the processing of my personal data for this event under RA 10173.',
        ]);
        if (! $formTemplate->fields()->exists()) {
            $formTemplate->fields()->create(['key' => 'local_church', 'label' => 'Local church / congregation', 'type' => 'text', 'applies_to' => 'each_attendee', 'sort_order' => 1]);
        }

        $event = Event::create([
            'venue_id' => $venue->id,
            'name' => 'Demo Grand Event '.now()->format('Y'),
            'slug' => 'demo-'.Str::lower(Str::random(5)),
            'starts_at' => now()->addDays(14)->setTime(9, 0),
            'ends_at' => now()->addDays(14)->setTime(18, 0),
            'status' => 'registration_open',
            'approved_capacity' => $venue->approved_capacity,
            'reentry_policy' => 'exit_scan_required',
            'registration_closes_at' => now()->addDays(13),
        ]);
        if ($loadTest) {
            $event->update(['capacity_override' => true, 'capacity_override_reason' => 'Load-test data (DEMO_LOADTEST=1), not a real seating plan']);
        }
        // The event's seating comes from the venue's zones and gates; walk-ins are sold in GA.
        $seating = app(EventSeating::class);
        $seating->sync($event);
        SeatGroup::where('event_id', $event->id)->where('code', 'GA')->update(['allow_walkin' => true]);
        $seating->sync($event);
        app(FormTemplateApplier::class)->apply($event, $formTemplate);
        $regular = $event->registrationTicketType();
        $groups = SeatGroup::where('event_id', $event->id)->orderBy('sort_order')->get()
            ->map(fn ($g) => [
                'model' => $g,
                // printed gates are spread over the zone's entry gates
                'gates' => DB::table('seat_group_gate_access as a')->join('event_gates as g', 'g.id', '=', 'a.gate_id')
                    ->where('a.seat_group_id', $g->id)->whereNull('a.effective_until')->whereIn('g.gate_type', ['entry', 'entry_exit'])
                    ->orderByDesc('a.is_primary')->orderBy('g.sort_order')->pluck('g.id')->all(),
                // numbered zones: seats in order
                'seats' => $g->numbered ? DB::table('venue_seats')->where('venue_zone_id', $g->venue_zone_id)->where('status', 'available')
                    ->orderBy('number')->get(['id', 'number', 'label'])->all() : null,
            ])->all();

        // Demo staff
        $sup = User::firstOrCreate(['email' => 'supervisor@kojc-ems.test'], ['name' => 'Gate Supervisor', 'password' => 'password123', 'status' => 'active', 'email_verified_at' => now()]);
        $sup->syncRoles(['Gate Supervisor']);
        $salt = bin2hex(random_bytes(16));
        $sup->forceFill(['scanner_pin_salt' => $salt, 'scanner_pin_hash' => ConfigBundleBuilder::hashPin('123456', $salt)])->save();
        foreach (['Registration Staff' => 'registration@kojc-ems.test', 'Event Admin' => 'eventadmin@kojc-ems.test'] as $role => $email) {
            User::firstOrCreate(['email' => $email], ['name' => $role, 'password' => 'password123', 'status' => 'active', 'email_verified_at' => now()])->syncRoles([$role]);
        }

        $this->attendees($event, $groups, $regular, $total);
        $this->command?->info("Demo event '{$event->name}' (/e/{$event->slug}). Supervisor PIN: 123456. Staff password: password123");
    }

    private function attendees(Event $event, array $groups, TicketType $type, int $total): void
    {
        [$key, $secret] = app(KeyStore::class)->signer('ticket');
        $first = ['Juan', 'Maria', 'Jose', 'Ana', 'Pedro', 'Rosa', 'Mark', 'Grace', 'John', 'Joy', 'Paolo', 'Liza', 'Ramon', 'Carmela', 'Noel', 'Divina'];
        $last = ['Dela Cruz', 'Santos', 'Reyes', 'Garcia', 'Mendoza', 'Torres', 'Flores', 'Gonzales', 'Bautista', 'Villanueva', 'Ramos', 'Aquino', 'Castillo', 'Rivera'];
        $expires = $event->ends_at->copy()->addHours(6);
        $now = now();
        $origin = config('ems.origin');
        // Fill seat groups proportionally to capacity.
        $capTotal = array_sum(array_map(fn ($g) => $g['model']->capacity, $groups));
        $ticketed = min($total, $capTotal);
        $quota = array_map(fn ($g) => (int) floor($ticketed * $g['model']->capacity / $capTotal), $groups);
        $quota[count($quota) - 1] += $ticketed - array_sum($quota);
        // Seat groups that allow walk-ins keep seats free for the kiosk (DEMO_WALKIN_RESERVE, default 500).
        $reserve = (int) env('DEMO_WALKIN_RESERVE', 500);
        $quota = array_map(fn ($q, $g) => min($q, $g['model']->capacity - ($g['model']->allow_walkin ? $reserve : 0)), $quota, $groups);
        $waitPos = 0;
        $counts = array_fill(0, count($groups), 0);
        $bar = $this->command?->getOutput()->createProgressBar($total);
        $usedCodes = [];
        $gi = 0;

        for ($offset = 0; $offset < $total; $offset += 1000) {
            $regs = $atts = $tix = $changes = [];
            for ($i = $offset; $i < min($total, $offset + 1000); $i++) {
                while ($gi < count($groups) && $counts[$gi] >= $quota[$gi]) {
                    $gi++;
                }
                $waitlisted = $gi >= count($groups);
                $group = $waitlisted ? null : $groups[$gi];
                if (! $waitlisted) {
                    $counts[$gi]++;
                }
                $regId = (string) Str::ulid()->toBase32();
                $attId = strtolower((string) Str::ulid());
                $ticketId = strtolower((string) Str::ulid());
                $regId = strtolower($regId);
                $phone = sprintf('+6391%08d', $i);
                $fn = $first[$i % count($first)];
                $ln = $last[intdiv($i, count($first)) % count($last)];
                do {
                    $code = Codes::random(10);
                } while (isset($usedCodes[$code]));
                $usedCodes[$code] = true;

                $regs[] = ['id' => $regId, 'event_id' => $event->id, 'reference_code' => Codes::random(4).str_pad(base_convert((string) $i, 10, 32), 4, '0', STR_PAD_LEFT),
                    'type' => 'individual', 'channel' => 'import', 'status' => $waitlisted ? 'waitlisted' : 'approved', 'waitlist_position' => $waitlisted ? ++$waitPos : null,
                    'leader_attendee_id' => $attId, 'consent_at' => $now, 'consent_version' => '1', 'approved_at' => $waitlisted ? null : $now, 'origin' => $origin, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now];
                $atts[] = ['id' => $attId, 'event_id' => $event->id, 'registration_id' => $regId, 'first_name' => $fn, 'last_name' => $ln,
                    'search_name' => strtolower("$fn $ln"), 'phone' => Crypt::encryptString($phone), 'phone_bidx' => BlindIndex::phone($phone),
                    'status' => 'active', 'origin' => $origin, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now];
                if ($waitlisted) {
                    continue;
                }
                $msg = QrCodec::message($key->kid, 0, $ticketId, $event->id, $group['model']->id, 1, $expires->getTimestamp());
                $n = $counts[$gi]; // 1-based position in the zone
                $seat = $group['seats'] ? $group['seats'][$n - 1] : null;
                $tix[] = ['id' => $ticketId, 'event_id' => $event->id, 'attendee_id' => $attId, 'ticket_type_id' => $type->id,
                    'seat_group_id' => $group['model']->id, 'venue_seat_id' => $seat?->id, 'seat_label' => $seat?->label,
                    'assigned_gate_id' => $group['gates'] ? $group['gates'][($n - 1) % count($group['gates'])] : null, 'short_code' => $code, 'status' => 'active',
                    'credential_version' => 1, 'is_walkin' => false, 'qr_payload' => QrCodec::encode($msg, sodium_crypto_sign_detached($msg, $secret)),
                    'signing_kid' => $key->kid, 'issued_at' => $now, 'expires_at' => $expires, 'origin' => $origin, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now];
                $changes[] = ['id' => strtolower((string) Str::ulid()), 'event_id' => $event->id, 'ticket_id' => $ticketId, 'from_status' => null, 'to_status' => 'active',
                    'credential_version' => 1, 'reason' => 'demo', 'origin' => $origin, 'changed_at' => $now];
            }
            DB::transaction(function () use ($regs, $atts, $tix, $changes) {
                DB::table('registrations')->insert($regs);
                DB::table('attendees')->insert($atts);
                if ($tix) {
                    DB::table('tickets')->insert($tix);
                    DB::table('ticket_status_changes')->insert($changes);
                }
            });
            $bar?->advance(count($atts));
        }
        $bar?->finish();
        $this->command?->newLine();
        foreach ($groups as $i => $g) {
            DB::table('seat_groups')->where('id', $g['model']->id)->update([
                'allocated_count' => $counts[$i],
                'seat_cursor' => $g['seats'] && $counts[$i] ? $g['seats'][$counts[$i] - 1]->number : 0,
            ]);
        }
    }
}
