<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DeviceEnrollmentToken;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\ScannerDevice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Credentials\QrImage;
use App\Services\Devices\DeviceHealth;
use App\Services\Devices\DeviceManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DeviceController extends Controller
{
    public function __construct(private DeviceManager $devices) {}

    /**
     * Configuration -> Devices: every scanner phone and kiosk, filtered by event.
     * `?event=none` lists phones enrolled ahead of time that wait for an event.
     */
    public function index(Request $request)
    {
        abort_unless($request->user()->can('devices.view'), 403);
        $events = Event::whereNotIn('status', ['archived'])->orderByDesc('starts_at')->get(['id', 'name', 'status', 'config_version']);
        $waitingMode = $request->query('event') === 'none' || $events->isEmpty();
        $eventId = $waitingMode ? null : ($request->query('event') ?: ($events->firstWhere('status', 'live') ?? $events->first())?->id);
        $event = $events->firstWhere('id', $eventId);
        $all = $request->query('scope') === 'all';

        $present = fn ($d) => DeviceHealth::present($d, $d->currentAssignment?->event_id === $event?->id ? $event?->config_version : null)
            + ['event' => $d->currentAssignment?->event?->name];
        $devices = ScannerDevice::with('currentAssignment.gate', 'currentAssignment.staff', 'currentAssignment.event:id,name', 'currentCredential')
            ->when(! $all && $event, fn ($q) => $q->whereHas('currentAssignment', fn ($a) => $a->where('event_id', $event->id)))
            ->when(! $all && $waitingMode, fn ($q) => $q->whereDoesntHave('currentAssignment'))
            ->orderBy('name')->get()->map($present);
        $waiting = $event
            ? ScannerDevice::whereDoesntHave('currentAssignment')->whereIn('status', ['active', 'suspended'])->orderBy('name')->get(['id', 'name', 'device_type', 'last_seen_at'])
            : [];

        return Inertia::render('config/devices', [
            'events' => $events->map->only(['id', 'name', 'status']),
            'event' => $event?->only(['id', 'name', 'config_version']),
            'waitingMode' => $waitingMode,
            'scope' => $all ? 'all' : 'event',
            'devices' => $devices,
            'waiting' => $waiting,
            'invitations' => DeviceEnrollmentToken::where('event_id', $event?->id)->with('gate:id,gate_code,name')->latest()->limit(30)->get()
                ->map(fn ($t) => $t->only(['id', 'label', 'device_type', 'expires_at', 'used_at', 'failed_attempts', 'created_at']) + [
                    'state' => $t->state(), 'gate' => $t->gate?->gate_code, 'code_hint' => $t->lookup.'-••••-••••',
                ]),
            'gates' => $event ? EventGate::where('event_id', $event->id)->orderBy('sort_order')->get(['id', 'gate_code', 'name', 'status']) : [],
            'staff' => User::where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'canManage' => $request->user()->can('devices.manage'),
            'canEnroll' => $request->user()->can('devices.enroll'),
            'pairing' => session('pairing'),
        ]);
    }

    public function invite(Request $request, ?Event $event = null)
    {
        abort_unless($request->user()->can('devices.enroll'), 403);
        $data = $request->validate([
            'gate_id' => ['nullable', Rule::exists('event_gates', 'id')->where('event_id', $event?->id)],
            'staff_user_id' => ['nullable', 'exists:users,id'],
            'label' => ['nullable', 'string', 'max:100'],
            'ttl_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'device_type' => ['nullable', Rule::in(['scanner', 'kiosk'])],
        ]);
        [$token, $code] = $this->devices->createInvitation(
            $event, isset($data['gate_id']) ? EventGate::find($data['gate_id']) : null,
            isset($data['staff_user_id']) ? User::find($data['staff_user_id']) : null,
            $data['device_type'] ?? 'scanner', $data['label'] ?? null, $data['ttl_minutes'] ?? null,
        );

        // The plaintext code is shown exactly once and never stored.
        return redirect('/config/devices?event='.($event?->id ?? 'none'))->with('pairing', [
            'code' => $code,
            'qr' => QrImage::svg('KOJC-PAIR:'.$code),
            'expires_at' => $token->expires_at,
            'label' => $token->label,
        ]);
    }

    public function revokeInvitation(Request $request, DeviceEnrollmentToken $token)
    {
        abort_unless($request->user()->can('devices.enroll'), 403);
        $this->devices->revokeInvitation($token);

        return back()->with('success', 'Pairing code revoked.');
    }

    /** Assign phones that were enrolled ahead of time to this event (one, or all of them; gates can be set per phone). */
    public function assignWaiting(Request $request, Event $event)
    {
        abort_unless($request->user()->can('devices.manage'), 403);
        $data = $request->validate([
            'device_ids' => ['required', 'array', 'min:1'],
            'device_ids.*' => ['string', 'exists:scanner_devices,id'],
            'gate_id' => ['nullable', Rule::exists('event_gates', 'id')->where('event_id', $event->id)],
        ]);
        $n = 0;
        foreach (ScannerDevice::whereIn('id', $data['device_ids'])->whereDoesntHave('currentAssignment')->get() as $device) {
            $this->devices->assign($device, $event, isset($data['gate_id']) ? EventGate::find($data['gate_id']) : null, null, 'assigned after enrollment');
            $n++;
        }

        return back()->with($n ? 'success' : 'error', $n
            ? "{$n} phone(s) assigned to {$event->name}. They download its tickets on their next sync (within a minute)."
            : 'Those phones are already assigned.');
    }

    /** Deletes a phone that never scanned (its credentials stop working). Phones with scans are kept: retire them instead. */
    public function destroy(Request $request, ScannerDevice $device)
    {
        abort_unless($request->user()->can('devices.manage'), 403);
        if (DB::table('checkin_events')->where('device_id', $device->id)->exists()) {
            return back()->with('error', "{$device->name} has scan records, so it was not deleted. Retire it on its page instead; it can no longer sync.");
        }
        app(AuditLogger::class)->log('device.deleted', $device, ['name' => $device->name, 'status' => $device->status], [], null, null, $device->id);
        $device->delete();

        return redirect('/config/devices')->with('success', "Device {$device->name} deleted. Its credential no longer works.");
    }

    public function show(Request $request, ScannerDevice $device)
    {
        $this->authorize('view', $device);
        $device->load(['currentAssignment.gate', 'currentAssignment.staff', 'currentAssignment.event', 'currentCredential']);
        $event = $device->currentAssignment?->event;

        return Inertia::render('devices/show', [
            'device' => DeviceHealth::present($device, $event?->config_version) + [
                'user_agent' => $device->user_agent, 'enrolled_at' => $device->enrolled_at, 'event' => $event?->only(['id', 'name', 'slug']),
            ],
            'assignments' => $device->assignments()->with('event:id,name', 'gate:id,gate_code,name', 'staff:id,name')->limit(50)->get(),
            'history' => $device->statusHistory()->with('actor:id,name')->limit(50)->get(),
            'credentials' => $device->credentials()->limit(20)->get(['id', 'scopes', 'issued_at', 'expires_at', 'last_used_at', 'revoked_at', 'revoke_reason']),
            'audit' => AuditLog::where('device_id', $device->id)->orWhere(fn ($q) => $q->where('subject_type', 'ScannerDevice')->where('subject_id', $device->id))
                ->latest('created_at')->limit(50)->get(['id', 'action', 'reason', 'user_id', 'created_at', 'new_values']),
            'scanStats' => \DB::table('checkin_events')->where('device_id', $device->id)->selectRaw('result_code, COUNT(*) as n')->groupBy('result_code')->pluck('n', 'result_code'),
            'gates' => EventGate::whereIn('event_id', Event::whereNotIn('status', ['archived', 'closed'])->select('id'))
                ->orderBy('sort_order')->get(['id', 'event_id', 'gate_code', 'name', 'status']),
            'events' => Event::whereNotIn('status', ['archived', 'closed'])->get(['id', 'name']),
            'staff' => User::where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'canManage' => $request->user()->can('devices.manage'),
        ]);
    }

    public function status(Request $request, ScannerDevice $device)
    {
        $this->authorize('update', $device);
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended', 'revoked', 'lost'])],
            'reason' => ['nullable', 'required_unless:status,active', 'string', 'max:500'],
        ]);
        try {
            $this->devices->setStatus($device, $data['status'], $data['reason'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Device is now {$data['status']}.");
    }

    public function assign(Request $request, ScannerDevice $device)
    {
        $this->authorize('update', $device);
        $data = $request->validate([
            'event_id' => ['required', 'exists:events,id'],
            'gate_id' => ['nullable', Rule::exists('event_gates', 'id')->where('event_id', $request->input('event_id'))],
            'staff_user_id' => ['nullable', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $this->devices->assign($device, Event::findOrFail($data['event_id']), isset($data['gate_id']) ? EventGate::find($data['gate_id']) : null,
            $data['staff_user_id'] ?? null, $data['reason'] ?? null);

        return back()->with('success', 'Assignment saved. The phone switches gates on its next sync.');
    }

    public function forceSync(ScannerDevice $device)
    {
        $this->authorize('update', $device);
        $this->devices->requestForceSync($device);

        return back()->with('success', 'Force re-sync requested — applies when the phone next connects.');
    }

    public function rotate(ScannerDevice $device)
    {
        $this->authorize('update', $device);
        $device->loadMissing('currentCredential');
        if ($device->currentCredential?->expires_at?->isPast()) {
            return back()->with('error', "The key of {$device->name} has already expired, so it cannot rotate. Use Renew expired key instead.");
        }
        try {
            $this->devices->requestRotation($device);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Key rotation requested for {$device->name}. The server issues a new key when the phone next connects and asks for it"
            .$this->whenSeen($device).'; it then appears under Keys on the device page.');
    }

    public function renew(ScannerDevice $device)
    {
        $this->authorize('update', $device);
        try {
            $this->devices->allowRenewal($device);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "{$device->name} may renew its expired key: it gets a new key the next time it connects"
            .$this->whenSeen($device).' (within '.config('ems.devices.renewal_window_days').' days). No new pairing code needed.');
    }

    /** ", which is offline now (last seen 35 minutes ago)" when the phone is not connected. */
    private function whenSeen(ScannerDevice $device): string
    {
        $stale = now()->subMinutes(config('ems.devices.stale_after_minutes'));
        if ($device->last_seen_at && $device->last_seen_at->gte($stale)) {
            return ' (it is online, so this takes about a minute)';
        }

        return $device->last_seen_at
            ? ' (it is offline now: last seen '.$device->last_seen_at->diffForHumans().')'
            : ' (it has not connected yet)';
    }
}
