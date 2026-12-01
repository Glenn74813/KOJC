<?php

use App\Jobs\DeliverTicketCredential;
use App\Models\ImportBatch;
use App\Models\Registration;
use App\Models\Setting;
use App\Models\SigningKey;
use App\Models\Ticket;
use App\Services\Printing\EscPosTicketPrinter;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Tests\Support\Scenario;

it('validates a CSV, reports bad rows, then imports only valid rows (groups included)', function () {
    Queue::fake([DeliverTicketCredential::class]);
    Storage::fake();
    $s = Scenario::make();
    $s->ticket(attendee: ['phone' => '09170000009']); // already registered
    $admin = Scenario::admin();
    $csv = "first_name,last_name,phone,email,seat_group_code,ticket_type_code,group_ref\n"
        ."Ana,Cruz,09171230001,ana@example.com,UB,REG,\n"
        ."Bad,Phone,12345,,GA,,\n"
        .",Missing,09171230002,,GA,,\n"
        ."Dup,Phone,09171230001,,GA,,\n"
        ."Old,Reg,09170000009,,GA,,\n"
        ."Ben,Santos,09171230003,,GA,REG,FAM\n"
        ."Cara,Santos,,,GA,REG,FAM\n"
        ."Zed,Zone,09171230004,,NOPE,,\n";

    $this->actingAs($admin)->post("/events/{$s->event->id}/imports", ['file' => UploadedFile::fake()->createWithContent('people.csv', $csv)])->assertRedirect();
    $batch = ImportBatch::firstOrFail();
    expect($batch->status)->toBe('validated')->and($batch->valid_rows)->toBe(3)->and($batch->invalid_rows)->toBe(5);
    $report = Storage::get($batch->report_path);
    expect($report)->toContain('invalid PH mobile number')->toContain('first_name is required')->toContain('duplicate phone in file')
        ->toContain('already registered')->toContain("unknown seat_group_code 'NOPE'");

    $this->actingAs($admin)->post("/events/{$s->event->id}/imports/{$batch->id}/commit")->assertRedirect();
    expect($batch->fresh()->status)->toBe('committed')->and($batch->fresh()->committed_rows)->toBe(3)
        ->and(Registration::where('channel', 'import')->count())->toBe(2)
        ->and(Registration::where('channel', 'import')->where('type', 'group')->first()->tickets()->count())->toBe(2)
        ->and(Ticket::whereHas('attendee', fn ($q) => $q->where('first_name', 'Ana'))->first()->seat_group_id)->toBe($s->ub->id);
});

it('registers a walk-in at the kiosk with a walk-in-signed ticket', function () {
    $s = Scenario::make();
    $staff = Scenario::userWithRole('Registration Staff');
    $this->actingAs($staff)->post("/events/{$s->event->id}/kiosk", ['first_name' => 'Walk', 'last_name' => 'In', 'seat_group_id' => $s->vip->id, 'print' => 'none'])
        ->assertSessionHasErrors('seat_group_id'); // VIP does not allow walk-ins
    $this->actingAs($staff)->post("/events/{$s->event->id}/kiosk", ['first_name' => 'Walk', 'last_name' => 'In', 'seat_group_id' => $s->ga->id, 'print' => 'none'])
        ->assertSessionHas('walkin');

    $t = Ticket::where('is_walkin', true)->firstOrFail();
    expect($t->attendee->registration->channel)->toBe('kiosk')
        ->and(SigningKey::where('kid', $t->signing_kid)->value('purpose'))->toBe('walkin');
    $this->actingAs($staff)->get("/events/{$s->event->id}/kiosk/tickets/{$t->id}/print")->assertOk();
});

it('formats ESC/POS output for thermal printers', function () {
    $s = Scenario::make();
    $t = $s->ticket();
    $spy = new class extends DummyPrintConnector
    {
        public string $captured = '';

        public function finalize(): void
        {
            $this->captured = $this->getData();
            parent::finalize();
        }
    };
    app(EscPosTicketPrinter::class)->print($t, $spy);

    expect($spy->captured)->toContain($t->short_code)->toContain($s->ga->name)->toContain("\x1dV"); // cut command
});

it('reports a friendly error when no printer is configured', function () {
    $s = Scenario::make();
    $staff = Scenario::userWithRole('Registration Staff');
    $this->actingAs($staff)->post("/events/{$s->event->id}/kiosk", ['first_name' => 'W', 'last_name' => 'I', 'seat_group_id' => $s->ga->id, 'print' => 'escpos'])
        ->assertSessionHas('walkin', fn ($w) => str_contains($w['printed'], 'No thermal printer configured'));
    expect(Setting::count())->toBe(0);
});

it('shows the issued walk-in ticket on screen and offers a printable receipt page', function () {
    $s = Scenario::make();
    $staff = Scenario::userWithRole('Registration Staff');
    $this->actingAs($staff)->post("/events/{$s->event->id}/kiosk", ['first_name' => 'Rhea', 'last_name' => 'Lim', 'seat_group_id' => $s->ga->id, 'print' => 'none']);
    $t = Ticket::where('is_walkin', true)->firstOrFail();

    $this->actingAs($staff)->withSession(['walkin' => ['ticket_id' => $t->id, 'short_code' => $t->short_code, 'name' => 'Rhea Lim', 'printed' => null]])
        ->get("/events/{$s->event->id}/kiosk")
        ->assertInertia(fn ($page) => $page->where('ticket.short_code', $t->short_code)->where('ticket.seat_group', 'General Admission')
            ->where('ticket.qr_svg', fn ($svg) => str_contains($svg, '<svg'))->has('recent', 1));

    $this->actingAs($staff)->get("/events/{$s->event->id}/kiosk/tickets/{$t->id}/print?mode=html")
        ->assertOk()->assertSee($t->short_code)->assertSee('Rhea Lim')->assertSee('window.print()', false);

    // Tickets of another event can't be shown here.
    $other = Scenario::make();
    $foreign = $other->ticket();
    $this->actingAs($staff)->get("/events/{$s->event->id}/kiosk?ticket={$foreign->id}")->assertInertia(fn ($page) => $page->where('ticket', null));
});

it('keeps proxied requests on https when the proxy is trusted', function () {
    config(['ems.trusted_proxies' => ['127.0.0.1']]);
    TrustProxies::at(['127.0.0.1']);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_PORT' => '9443', 'HTTP_HOST' => '192.168.1.17:9443'])
        ->get('/login')->assertOk();
    expect(request()->isSecure())->toBeTrue()->and(request()->getPort())->toBe(9443);
    TrustProxies::at([]);
});
