<?php

namespace Database\Seeders;

use App\Actions\Setup\FormTemplateApplier;
use App\Actions\Setup\SeatingPlanApplier;
use App\Models\Event;
use App\Models\FormTemplate;
use App\Models\SeatGroup;
use App\Models\SeatingPlan;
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
 * Demo / load-test data: one event at the 75,000-seat arena with zones, 12 gates,
 * 4 seat groups (one per zone) and DEMO_ATTENDEES (default 100,000) attendees with signed tickets.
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
            'VIP' => ['VIP Section', 500],
            'UBX' => ['Upper Box', 300],
            'LB' => ['Lower Box', 30000],
            'GA' => ['General Admission', 44200],
        ])->map(fn ($z, $code) => $venue->zones()->updateOrCreate(['code' => $code], ['name' => $z[0], 'capacity' => (int) floor($z[1] * $scale)]));

        // Gates belong to the venue (Configuration -> Venues, zones & gates).
        $gateZone = fn (int $i) => match (true) {
            $i === 1 => 'VIP', $i === 2 => 'UBX', $i <= 6 => 'LB', default => 'GA'
        };
        $venueGates = [];
        foreach (range(1, 10) as $i) {
            $venueGates[$i] = $venue->gates()->updateOrCreate(['gate_code' => "G{$i}"], ['name' => "Gate {$i}", 'gate_type' => 'entry', 'sort_order' => $i, 'venue_zone_id' => $zones[$gateZone($i)]->id]);
        }
        $venue->gates()->updateOrCreate(['gate_code' => 'X1'], ['name' => 'Main exit', 'gate_type' => 'exit', 'sort_order' => 11, 'venue_zone_id' => $zones['GA']->id]);
        $venue->gates()->updateOrCreate(['gate_code' => 'C1'], ['name' => 'VIP lounge checkpoint', 'gate_type' => 'internal_checkpoint', 'sort_order' => 12, 'venue_zone_id' => $zones['VIP']->id]);

        // A reusable seating plan (Configuration -> Seating plans): one seat group per zone.
        $seatingPlan = SeatingPlan::create(['venue_id' => $venue->id, 'name' => 'Standard 4-zone plan', 'description' => 'One seat group per zone; walk-ins in General Admission.']);
        $planRows = [
            ['VIP', 'VIP', 500, 'VIP', [1], false, '#a855f7'],
            ['Upper Box', 'UBX', 300, 'UBX', [2], false, '#f59e0b'],
            ['Lower Box', 'LB', 30000, 'LB', [3, 4, 5, 6], false, '#2563eb'],
            ['General Admission', 'GA', 44200, 'GA', [7, 8, 9, 10], true, '#16a34a'],
        ];
        $planGroups = [];
        foreach ($planRows as $i => [$name, $code, $cap, $zone, $gateNos, $walkin, $color]) {
            $pg = $seatingPlan->groups()->create(['venue_zone_id' => $zones[$zone]->id, 'code' => $code, 'name' => $name, 'capacity' => (int) floor($cap * $scale),
                'allow_walkin' => $walkin, 'color' => $color, 'sort_order' => $i]);
            foreach ($gateNos as $j => $no) {
                $pg->gates()->create(['venue_gate_id' => $venueGates[$no]->id, 'is_primary' => $j === 0]);
            }
            $planGroups[$code] = $pg;
        }
        $seatingPlan->ticketTypes()->create(['code' => 'REG', 'name' => 'Regular', 'default_group_id' => $planGroups['GA']->id]);
        $seatingPlan->ticketTypes()->create(['code' => 'WALKIN', 'name' => 'Walk-in', 'is_walkin' => true, 'default_group_id' => $planGroups['GA']->id]);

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
        // The event copies the pre-created configuration.
        app(FormTemplateApplier::class)->apply($event, $formTemplate);
        app(SeatingPlanApplier::class)->apply($event, $seatingPlan);
        $regular = TicketType::where('event_id', $event->id)->where('code', 'REG')->firstOrFail();
        $groups = SeatGroup::where('event_id', $event->id)->orderBy('sort_order')->get()
            ->map(fn ($g) => ['model' => $g, 'primary' => $g->primaryGate()?->id])->all();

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
                $tix[] = ['id' => $ticketId, 'event_id' => $event->id, 'attendee_id' => $attId, 'ticket_type_id' => $type->id,
                    'seat_group_id' => $group['model']->id, 'assigned_gate_id' => $group['primary'], 'short_code' => $code, 'status' => 'active',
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
            DB::table('seat_groups')->where('id', $g['model']->id)->update(['allocated_count' => $counts[$i]]);
        }
    }
}
