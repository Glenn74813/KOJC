<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdmissionConflict;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\ScannerDevice;
use App\Services\AuditLogger;
use App\Services\Devices\DeviceHealth;
use App\Services\Reports\EventStats;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request, Event $event, EventStats $stats)
    {
        abort_unless($request->user()->can('reports.view'), 403);
        $devices = ScannerDevice::whereHas('assignments', fn ($q) => $q->where('event_id', $event->id))
            ->with('currentAssignment.gate', 'currentAssignment.staff')->get()
            ->map(fn ($d) => DeviceHealth::present($d, $event->config_version));

        return Inertia::render('events/reports', [
            'event' => $event->only(['id', 'name', 'slug']),
            'seatGroups' => $stats->seatGroups($event),
            'wrongGate' => $stats->wrongGate($event),
            'exceptions' => $stats->exceptions($event),
            'reconciliation' => $stats->reconciliation($event),
            'devices' => $devices,
            'canExport' => $request->user()->can('attendees.export') || $request->user()->can('audit.view'),
        ]);
    }

    public function reviewConflict(Request $request, Event $event, AdmissionConflict $conflict, AuditLogger $audit)
    {
        abort_unless($request->user()->can('checkins.override') && $conflict->event_id === $event->id, 403);
        $data = $request->validate(['status' => ['required', Rule::in(['reviewed', 'dismissed'])], 'notes' => ['required', 'string', 'max:2000']]);
        $conflict->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        $audit->log('conflict.'.$data['status'], $conflict, [], [], $data['notes'], $event->id);

        return back()->with('success', 'Conflict updated.');
    }

    /** CSV exports. Every export is audited (RA 10173). */
    public function export(Request $request, Event $event, string $type, AuditLogger $audit): StreamedResponse
    {
        $user = $request->user();
        $allowed = match ($type) {
            'audit' => $user->can('audit.view'),
            'attendees' => $user->can('attendees.export'),
            'checkins', 'exceptions' => $user->can('reports.view'),
            default => false,
        };
        abort_unless($allowed, 403);
        $audit->log('export.'.$type, $event, [], ['filters' => $request->query()], null, $event->id);

        return response()->streamDownload(function () use ($event, $type) {
            $out = fopen('php://output', 'w');
            match ($type) {
                'audit' => $this->auditCsv($out, $event),
                'attendees' => $this->attendeesCsv($out, $event),
                'checkins' => $this->checkinsCsv($out, $event),
                'exceptions' => $this->exceptionsCsv($out, $event),
            };
            fclose($out);
        }, "{$event->slug}-{$type}-".now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function auditCsv($out, Event $event): void
    {
        Csv::put($out, ['time', 'action', 'user', 'device', 'subject', 'subject_id', 'reason', 'old', 'new', 'origin', 'ip']);
        // Paged by id (ULIDs, in time order): paging by created_at repeats or skips rows written in the same second.
        AuditLog::where(fn ($q) => $q->where('event_id', $event->id)->orWhereNull('event_id'))->with('user:id,name')
            ->chunkById(2000, function ($rows) use ($out) {
                foreach ($rows as $r) {
                    Csv::put($out, [$r->created_at, $r->action, $r->user?->name, $r->device_id, $r->subject_type, $r->subject_id, $r->reason,
                        json_encode($r->old_values), json_encode($r->new_values), $r->origin, $r->ip]);
                }
            });
    }

    private function attendeesCsv($out, Event $event): void
    {
        Csv::put($out, ['reference', 'registration_status', 'first_name', 'last_name', 'phone', 'email', 'ticket_code', 'ticket_status', 'seat_group', 'checked_in']);
        $event->attendees()->with(['registration:id,reference_code,status', 'tickets.seatGroup:id,name', 'tickets.admission'])
            ->chunk(1000, function ($rows) use ($out) {
                foreach ($rows as $a) {
                    foreach ($a->tickets->whenEmpty(fn ($c) => $c->push(null)) as $t) {
                        Csv::put($out, [$a->registration->reference_code, $a->registration->status, $a->first_name, $a->last_name, $a->phone, $a->email,
                            $t?->short_code, $t?->status, $t?->seatGroup?->name, $t?->admission?->admit_count > 0 ? 'yes' : 'no']);
                    }
                }
            });
    }

    private function checkinsCsv($out, Event $event): void
    {
        Csv::put($out, ['id', 'device_scanned_at', 'received_at', 'result', 'admitted', 'input', 'direction', 'ticket', 'seat_group', 'assigned_gate', 'scanned_gate', 'device', 'override_by', 'override_reason']);
        \DB::table('checkin_events as c')->where('c.event_id', $event->id)
            ->leftJoin('tickets as t', 't.id', '=', 'c.ticket_id')->leftJoin('seat_groups as s', 's.id', '=', 'c.seat_group_id')
            ->leftJoin('event_gates as ag', 'ag.id', '=', 'c.assigned_gate_id')->leftJoin('event_gates as sg', 'sg.id', '=', 'c.scanned_gate_id')
            ->leftJoin('scanner_devices as d', 'd.id', '=', 'c.device_id')->leftJoin('users as u', 'u.id', '=', 'c.override_by')
            ->select('c.id', 'c.device_scanned_at', 'c.received_at', 'c.result_code', 'c.admitted', 'c.input_method', 'c.direction', 't.short_code',
                's.name as seat_group', 'ag.gate_code as assigned_gate', 'sg.gate_code as scanned_gate', 'd.name as device', 'u.name as override_by', 'c.override_reason')
            // Paged by scan id (ULIDs made on the phone at scan time, so in scan order): paging by time repeated or
            // skipped rows when an offline phone uploaded older scans during the export.
            ->chunkById(5000, function ($rows) use ($out) {
                foreach ($rows as $r) {
                    Csv::put($out, (array) $r);
                }
            }, 'c.id', 'id');
    }

    private function exceptionsCsv($out, Event $event): void
    {
        Csv::put($out, ['id', 'result', 'device_scanned_at', 'received_at', 'override_reason', 'ticket', 'gate', 'device', 'override_by']);
        foreach (app(EventStats::class)->exceptions($event, 100000) as $r) {
            Csv::put($out, (array) $r);
        }
    }
}
