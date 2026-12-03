<?php

namespace App\Services\Reports;

use App\Models\Event;
use App\Models\ScannerDevice;
use App\Services\Devices\DeviceHealth;
use App\Support\ResultCode;
use Illuminate\Support\Facades\DB;

/** Numbers for the live dashboard and operations reports. */
class EventStats
{
    public function live(Event $event): array
    {
        $since = now()->subMinutes(30);
        $admitting = ResultCode::ADMITTING;

        $inside = DB::table('ticket_admissions')->where('event_id', $event->id)->where('state', 'inside')->count();
        $uniqueAdmitted = DB::table('ticket_admissions')->where('event_id', $event->id)->where('admit_count', '>', 0)->count();

        $byGate = DB::table('event_gates as g')->where('g.event_id', $event->id)
            // event_id in the join lets MySQL use the (event_id, scanned_gate_id, …) index instead of scanning every event's scans
            ->leftJoin('checkin_events as c', fn ($j) => $j->on('c.event_id', '=', 'g.event_id')->on('c.scanned_gate_id', '=', 'g.id'))
            ->groupBy('g.id', 'g.gate_code', 'g.name', 'g.gate_type', 'g.status', 'g.sort_order')
            ->orderBy('g.sort_order')
            ->selectRaw("g.id, g.gate_code, g.name, g.gate_type, g.status,
                SUM(c.result_code IN ('".implode("','", $admitting)."')) as admitted,
                SUM(c.result_code = 'EXIT_OK') as exits,
                SUM(c.result_code = 'WRONG_GATE') as wrong_gate,
                SUM(c.result_code = 'DUPLICATE') as duplicates,
                SUM(c.result_code LIKE 'DENIED%') as denied,
                SUM(c.result_code = 'OVERRIDE_ADMITTED') as overrides,
                SUM(c.device_scanned_at >= ? AND c.result_code IN ('".implode("','", $admitting)."')) as last30", [$since])
            ->get();

        $perMinute = DB::table('checkin_events')->where('event_id', $event->id)->where('device_scanned_at', '>=', $since)
            ->selectRaw("DATE_FORMAT(device_scanned_at, '%Y-%m-%dT%H:%i:00Z') as minute, COUNT(*) as scans, SUM(admitted) as admitted")
            ->groupBy('minute')->orderBy('minute')->get();

        $devices = ScannerDevice::whereHas('currentAssignment', fn ($q) => $q->where('event_id', $event->id))
            ->with('currentAssignment.gate')->get()->map(fn ($d) => DeviceHealth::present($d, $event->config_version));

        return [
            'generated_at' => now()->toIso8601String(),
            'capacity' => (int) $event->approved_capacity,
            'inside' => $inside,
            'unique_admitted' => $uniqueAdmitted,
            'tickets_active' => DB::table('tickets')->where('event_id', $event->id)->where('status', 'active')->count(),
            'scans_last_minute' => (int) DB::table('checkin_events')->where('event_id', $event->id)->where('device_scanned_at', '>=', now()->subMinute())->count(),
            'gates' => $byGate,
            'seat_groups' => $this->seatGroups($event),
            'per_minute' => $perMinute,
            'open_conflicts' => DB::table('admission_conflicts')->where('event_id', $event->id)->where('status', 'open')->count(),
            'devices' => [
                'total' => $devices->count(),
                'online' => $devices->filter(fn ($d) => ! in_array('offline', $d['flags'], true))->count(),
                'pending_uploads' => $devices->sum('pending_queue_count'),
                'attention' => $devices->filter(fn ($d) => count(array_intersect($d['flags'], ['offline', 'stale_config', 'low_battery', 'lease_expired', 'revoked', 'lost'])) > 0)->values(),
            ],
        ];
    }

    public function seatGroups(Event $event): array
    {
        $tickets = DB::table('tickets')->where('event_id', $event->id)
            ->selectRaw("seat_group_id, SUM(status = 'active') as issued, SUM(status <> 'active') as voided")->groupBy('seat_group_id')->get()->keyBy('seat_group_id');
        $checked = DB::table('ticket_admissions as a')->join('tickets as t', 't.id', '=', 'a.ticket_id')->where('a.event_id', $event->id)
            ->selectRaw("t.seat_group_id, SUM(a.admit_count > 0) as checked_in, SUM(a.state = 'inside') as inside")->groupBy('t.seat_group_id')->get()->keyBy('seat_group_id');

        return $event->seatGroups()->get()->map(fn ($g) => [
            'id' => $g->id, 'code' => $g->code, 'name' => $g->name, 'color' => $g->color, 'status' => $g->status,
            'capacity' => $g->capacity,
            'allocated' => $g->allocated_count,
            'issued' => (int) ($tickets[$g->id]->issued ?? 0),
            'voided' => (int) ($tickets[$g->id]->voided ?? 0),
            'checked_in' => (int) ($checked[$g->id]->checked_in ?? 0),
            'inside' => (int) ($checked[$g->id]->inside ?? 0),
            'remaining' => max(0, $g->capacity - $g->allocated_count),
        ])->all();
    }

    public function wrongGate(Event $event): array
    {
        $base = DB::table('checkin_events as c')->where('c.event_id', $event->id)->where('c.result_code', ResultCode::WRONG_GATE);

        return [
            'by_gate' => (clone $base)->leftJoin('event_gates as g', 'g.id', '=', 'c.scanned_gate_id')
                ->leftJoin('event_gates as ag', 'ag.id', '=', 'c.assigned_gate_id')
                ->selectRaw("CONCAT(COALESCE(g.gate_code,'?'), ' → should be ', COALESCE(ag.gate_code,'?')) as label, COUNT(*) as n")
                ->groupBy('label')->orderByDesc('n')->get(),
            'by_seat_group' => (clone $base)->leftJoin('seat_groups as s', 's.id', '=', 'c.seat_group_id')
                ->selectRaw("COALESCE(s.name, 'Unknown') as label, COUNT(*) as n")->groupBy('label')->orderByDesc('n')->get(),
            'by_hour' => (clone $base)->selectRaw("DATE_FORMAT(c.device_scanned_at, '%Y-%m-%dT%H:00:00Z') as label, COUNT(*) as n")
                ->groupBy('label')->orderBy('label')->get(),
        ];
    }

    public function exceptions(Event $event, int $limit = 300): array
    {
        return DB::table('checkin_events as c')->where('c.event_id', $event->id)
            ->whereIn('c.result_code', [ResultCode::DUPLICATE, ResultCode::OVERRIDE_ADMITTED, ResultCode::WRONG_GATE])
            ->leftJoin('tickets as t', 't.id', '=', 'c.ticket_id')
            ->leftJoin('event_gates as g', 'g.id', '=', 'c.scanned_gate_id')
            ->leftJoin('scanner_devices as d', 'd.id', '=', 'c.device_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.override_by')
            ->orderByDesc('c.device_scanned_at')->limit($limit)
            ->get(['c.id', 'c.result_code', 'c.device_scanned_at', 'c.received_at', 'c.override_reason', 't.short_code', 'g.gate_code', 'd.name as device', 'u.name as override_by'])
            ->all();
    }

    /** Offline reconciliation: how late scans arrived per device, plus conflicts. */
    public function reconciliation(Event $event): array
    {
        return [
            'by_device' => DB::table('checkin_events as c')->where('c.event_id', $event->id)
                ->leftJoin('scanner_devices as d', 'd.id', '=', 'c.device_id')
                ->groupBy('c.device_id', 'd.name')
                ->selectRaw('d.name as device, COUNT(*) as scans,
                    SUM(TIMESTAMPDIFF(SECOND, c.device_scanned_at, c.received_at) > 60) as uploaded_late,
                    MAX(TIMESTAMPDIFF(SECOND, c.device_scanned_at, c.received_at)) as max_delay_seconds,
                    MAX(c.received_at) as last_received')
                ->orderByDesc('uploaded_late')->get(),
            'conflicts' => DB::table('admission_conflicts as a')->where('a.event_id', $event->id)
                ->leftJoin('tickets as t', 't.id', '=', 'a.ticket_id')
                ->orderByRaw("a.status = 'open' DESC")->orderByDesc('a.created_at')->limit(300)
                ->get(['a.id', 'a.type', 'a.status', 'a.checkin_ids', 'a.device_ids', 'a.notes', 'a.created_at', 't.short_code']),
        ];
    }
}
