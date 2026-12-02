<?php

use App\Models\AuditLog;
use App\Services\AuditLogger;
use App\Support\AuditDescriber;
use Tests\Support\Scenario;

it('describes audit entries in plain text with names instead of ids', function () {
    $s = Scenario::make();
    $ticket = $s->ticket();
    $audit = app(AuditLogger::class);
    $audit->log('ticket.seat_group_changed', $ticket, ['seat_group_id' => $s->ga->id], ['seat_group_id' => $s->vip->id], 'Upgrade');
    $audit->log('gate.disabled', $s->g2, ['status' => 'active'], ['status' => 'inactive']);
    $audit->log('venue.updated', null, ['allow_walkin' => false, 'phone' => '0917'], ['allow_walkin' => true, 'phone' => '0918']);

    $logs = AuditLog::orderBy('created_at')->orderBy('id')->get();
    $d = app(AuditDescriber::class)->describe($logs);
    [$move, $gate, $misc] = $logs->map(fn ($l) => $d[$l->id])->all();

    expect($move['summary'])->toBe('Moved ticket to another zone')
        ->and($move['subject'])->toBe('Ticket '.$ticket->short_code)
        ->and($move['changes'][0]['label'])->toBe('Zone')
        ->and($move['changes'][0]['from'])->toContain($s->ga->name)
        ->and($move['changes'][0]['to'])->toContain($s->vip->name)
        ->and($gate['summary'])->toBe('Gate disabled')
        ->and($gate['changes'][0])->toBe(['label' => 'Status', 'from' => 'active', 'to' => 'inactive'])
        ->and($misc['changes'])->toContain(['label' => 'Walk-ins', 'from' => 'No', 'to' => 'Yes'])
        ->and($misc['changes'])->toContain(['label' => 'Phone', 'from' => '(hidden)', 'to' => '(hidden)']);
});
