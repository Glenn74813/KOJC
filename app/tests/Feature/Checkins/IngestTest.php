<?php

use App\Actions\Checkins\AdmissionProjector;
use App\Actions\Tickets\TicketService;
use App\Models\AdmissionConflict;
use App\Models\CheckinEvent;
use App\Models\TicketAdmission;
use Tests\Support\FakePhone;
use Tests\Support\Scenario;

function admit(FakePhone $phone, Scenario $s, $ticket, $gate, string $code = 'VALID', ?int $at = null): array
{
    return $phone->scan([
        'event_id' => $s->event->id, 'ticket_id' => $ticket->id, 'result_code' => $code, 'seat_group_id' => $ticket->seat_group_id,
        'assigned_gate_id' => $ticket->assigned_gate_id, 'scanned_gate_id' => $gate->id,
    ] + ($at ? ['device_scanned_at' => $at] : []));
}

it('stores uploads idempotently and preserves device timestamps and ids', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $scannedAt = now()->subMinutes(42)->getTimestampMs();
    $event = admit($phone, $s, $ticket, $s->g3, at: $scannedAt);

    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$event]])->assertOk()->assertJson(['acked' => [$event['id']]]);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$event, $event]])->assertOk()->assertJson(['acked' => [$event['id']]]);

    $stored = CheckinEvent::find($event['id']);
    expect(CheckinEvent::count())->toBe(1)
        ->and($stored->device_scanned_at->getTimestampMs())->toBe($scannedAt)
        ->and($stored->received_at)->not->toBeNull()
        ->and($stored->device_id)->toBe($phone->deviceId)
        ->and(TicketAdmission::find($ticket->id)->state)->toBe('inside')
        ->and(TicketAdmission::find($ticket->id)->admit_count)->toBe(1);
});

it('records wrong-gate attempts without counting them as admitted', function () {
    $s = Scenario::make();
    $ticket = $s->ticket($s->vip, $s->vipType);
    $phone = FakePhone::enrolled($this, $s, $s->g2);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [admit($phone, $s, $ticket, $s->g2, 'WRONG_GATE')]])->assertOk();

    $e = CheckinEvent::first();
    expect($e->result_code)->toBe('WRONG_GATE')->and($e->admitted)->toBeFalse()
        ->and($e->assigned_gate_id)->toBe($s->g1->id)->and($e->scanned_gate_id)->toBe($s->g2->id)
        ->and(TicketAdmission::find($ticket->id))->toBeNull();
});

it('records supervisor overrides with the authorizer and mandatory reason', function () {
    $s = Scenario::make();
    $ticket = $s->ticket($s->vip, $s->vipType);
    $sup = Scenario::userWithRole('Gate Supervisor');
    $phone = FakePhone::enrolled($this, $s, $s->g2);
    $missingReason = admit($phone, $s, $ticket, $s->g2, 'OVERRIDE_ADMITTED') + ['override_by' => $sup->id];
    $r = $phone->call('POST', '/api/device/v1/checkins', ['events' => [$missingReason]])->assertOk();
    expect($r->json('rejected'))->toHaveKey($missingReason['id']);

    $ok = admit($phone, $s, $ticket, $s->g2, 'OVERRIDE_ADMITTED') + ['override_by' => $sup->id, 'override_reason' => 'Gate 1 closed for crowding'];
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$ok]])->assertOk();
    $e = CheckinEvent::find($ok['id']);
    expect($e->override_by)->toBe($sup->id)->and($e->override_reason)->toBe('Gate 1 closed for crowding')->and($e->admitted)->toBeTrue();
});

it('detects the same ticket admitted by two disconnected phones', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $a = FakePhone::enrolled($this, $s, $s->g3);
    $b = FakePhone::enrolled($this, $s, $s->g2);
    $t0 = now()->subMinutes(10)->getTimestampMs();

    // Phone B syncs first, phone A's earlier scan arrives later (out of order).
    $b->call('POST', '/api/device/v1/checkins', ['events' => [admit($b, $s, $ticket, $s->g2, at: $t0 + 60_000)]])->assertOk();
    $a->call('POST', '/api/device/v1/checkins', ['events' => [admit($a, $s, $ticket, $s->g3, at: $t0)]])->assertOk();

    $conflict = AdmissionConflict::first();
    expect($conflict)->not->toBeNull()
        ->and($conflict->type)->toBe('multi_device_admission')
        ->and(collect($conflict->device_ids)->sort()->values()->all())->toBe(collect([$a->deviceId, $b->deviceId])->sort()->values()->all())
        ->and(TicketAdmission::find($ticket->id)->admit_count)->toBe(2)
        ->and(TicketAdmission::find($ticket->id)->first_admitted_at->getTimestampMs())->toBe($t0);
});

it('does not flag legitimate re-entry after an exit scan', function () {
    $s = Scenario::make(['reentry_policy' => 'exit_scan_required']);
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $t = now()->subMinutes(30)->getTimestampMs();
    $events = [
        admit($phone, $s, $ticket, $s->g3, 'VALID', $t),
        admit($phone, $s, $ticket, $s->exit, 'EXIT_OK', $t + 60_000) + ['direction' => 'out'],
        admit($phone, $s, $ticket, $s->g3, 'REENTRY_OK', $t + 120_000),
    ];
    $phone->call('POST', '/api/device/v1/checkins', ['events' => $events])->assertOk();

    expect(AdmissionConflict::count())->toBe(0)->and(TicketAdmission::find($ticket->id)->state)->toBe('inside');
});

it('flags admissions of tickets that were already revoked', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    app(TicketService::class)->changeStatus($ticket, 'revoked', 'fraud');
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $this->travel(1)->minutes();
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [admit($phone, $s, $ticket, $s->g3)]])->assertOk();

    expect(AdmissionConflict::where('type', 'admitted_after_revocation')->count())->toBe(1);
});

it('rebuilds the admissions projection from the append-only log', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [admit($phone, $s, $ticket, $s->g3)]])->assertOk();
    TicketAdmission::query()->delete();

    expect(app(AdmissionProjector::class)->rebuild($s->event->id))->toBe(1)
        ->and(TicketAdmission::find($ticket->id)->state)->toBe('inside');
});

it('refuses to update or delete check-in events', function () {
    $s = Scenario::make();
    $phone = FakePhone::enrolled($this, $s, $s->g3);
    $e = admit($phone, $s, $s->ticket(), $s->g3);
    $phone->call('POST', '/api/device/v1/checkins', ['events' => [$e]]);
    CheckinEvent::find($e['id'])->update(['result_code' => 'DENIED_STATUS']);
})->throws(LogicException::class);

it('rejects scans for events the device is not assigned to, foreign tickets and unauthorized approvers', function () {
    $s = Scenario::make();
    $other = Scenario::make(['slug' => 'other-event', 'name' => 'Other event']);
    $theirs = $other->ticket();
    $mine = $s->ticket($s->vip, $s->vipType);
    $phone = FakePhone::enrolled($this, $s, $s->g2);

    $crossEvent = admit($phone, $other, $theirs, $other->g3);
    $foreignTicket = ['event_id' => $s->event->id] + admit($phone, $other, $theirs, $s->g3);
    $scanner = Scenario::userWithRole('Gate Scanner');
    $badApprover = admit($phone, $s, $mine, $s->g2, 'OVERRIDE_ADMITTED') + ['override_by' => $scanner->id, 'override_reason' => 'trust me'];

    $r = $phone->call('POST', '/api/device/v1/checkins', ['events' => [$crossEvent, $foreignTicket, $badApprover]])->assertOk();

    expect($r->json('acked'))->toBe([])
        ->and($r->json('rejected.'.$crossEvent['id']))->toBe('device is not assigned to this event')
        ->and($r->json('rejected.'.$foreignTicket['id']))->toBe('ticket is not in this event')
        ->and($r->json('rejected.'.$badApprover['id']))->toBe('override_by may not approve overrides')
        ->and(CheckinEvent::count())->toBe(0)
        ->and(TicketAdmission::find($theirs->id))->toBeNull();
});
