<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Registration\RegisterWalkIn;
use App\Exceptions\CapacityExceeded;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\SeatGroup;
use App\Models\Setting;
use App\Models\Ticket;
use App\Services\AuditLogger;
use App\Services\Credentials\KeyStore;
use App\Services\Credentials\TicketPdf;
use App\Services\Printing\EscPosTicketPrinter;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Throwable;

class KioskController extends Controller
{
    public function show(Request $request, Event $event, KeyStore $keys)
    {
        abort_unless($request->user()->can('kiosk.use'), 403);

        return Inertia::render('events/kiosk', [
            'event' => $event->only(['id', 'name', 'slug']),
            'seatGroups' => $event->seatGroups()->where('allow_walkin', true)->where('status', 'active')
                ->get(['id', 'name', 'capacity', 'allocated_count']),
            'printer' => Setting::where('event_id', $event->id)->where('key', 'kiosk.printer')->value('value'),
            'canSign' => $keys->canSign('walkin'),
            'last' => session('walkin'),
        ]);
    }

    public function store(Request $request, Event $event, RegisterWalkIn $walkIn)
    {
        abort_unless($request->user()->can('kiosk.use'), 403);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', function ($a, $v, $fail) {
                if ($v && ! PhoneNumber::isValid($v)) {
                    $fail('Enter a valid PH mobile number or leave it blank.');
                }
            }],
            'seat_group_id' => ['required', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)->where('allow_walkin', true)],
            'print' => ['nullable', Rule::in(['escpos', 'none'])],
        ]);
        try {
            $ticket = $walkIn->handle($event, $data, SeatGroup::findOrFail($data['seat_group_id']));
        } catch (CapacityExceeded) {
            return back()->with('error', 'That seat group is full.');
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $printed = null;
        if (($data['print'] ?? 'escpos') === 'escpos') {
            $printed = $this->printEscPos($event, $ticket);
        }

        return back()->with('walkin', [
            'ticket_id' => $ticket->id, 'short_code' => $ticket->short_code,
            'name' => $data['first_name'].' '.$data['last_name'], 'printed' => $printed,
        ]);
    }

    public function print(Request $request, Event $event, Ticket $ticket, TicketPdf $pdf)
    {
        abort_unless($request->user()->can('kiosk.use') && $ticket->event_id === $event->id, 403);
        if ($request->query('mode') === 'escpos') {
            $result = $this->printEscPos($event, $ticket);

            return back()->with($result === true ? 'success' : 'error', $result === true ? 'Sent to printer.' : $result);
        }

        return $pdf->render($ticket, 'ticket')->stream("walkin-{$ticket->short_code}.pdf");
    }

    public function printer(Request $request, Event $event, AuditLogger $audit)
    {
        abort_unless($request->user()->can('events.manage'), 403);
        $data = $request->validate(['host' => ['nullable', 'string', 'max:100'], 'port' => ['nullable', 'integer', 'between:1,65535']]);
        $setting = Setting::updateOrCreate(['event_id' => $event->id, 'key' => 'kiosk.printer'], ['value' => $data, 'updated_by' => $request->user()->id]);
        $audit->log('kiosk.printer_configured', $setting, [], $data, null, $event->id);

        return back()->with('success', 'Printer saved.');
    }

    /** @return true|string true on success, otherwise an error message for staff */
    private function printEscPos(Event $event, Ticket $ticket): bool|string
    {
        $printer = Setting::where('event_id', $event->id)->where('key', 'kiosk.printer')->value('value');
        if (empty($printer['host'])) {
            return 'No thermal printer configured — use "Print PDF" instead.';
        }
        try {
            app(EscPosTicketPrinter::class)->print($ticket, null, $printer['host'], (int) ($printer['port'] ?? 9100));

            return true;
        } catch (Throwable $e) {
            return 'Printer error: '.$e->getMessage();
        }
    }
}
