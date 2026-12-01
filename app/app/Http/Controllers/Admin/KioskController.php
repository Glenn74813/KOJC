<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Registration\RegisterWalkIn;
use App\Exceptions\CapacityExceeded;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Services\Credentials\KeyStore;
use App\Services\Credentials\QrImage;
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
        // The ticket shown on screen: the one just issued, or one picked from "Recent walk-ins".
        $showId = $request->query('ticket') ?? session('walkin')['ticket_id'] ?? null;
        $shown = $showId ? Ticket::with(['attendee', 'seatGroup', 'assignedGate'])->where('event_id', $event->id)->find($showId) : null;

        return Inertia::render('events/kiosk', [
            'ticket' => $shown ? [
                'id' => $shown->id,
                'name' => $shown->attendee->first_name.' '.$shown->attendee->last_name,
                'short_code' => $shown->short_code,
                'status' => $shown->status,
                'seat_group' => $shown->seatGroup->name,
                'seat' => $shown->seat_label,
                'gate' => $shown->assignedGate ? $shown->assignedGate->gate_code.' – '.$shown->assignedGate->name : null,
                'qr_svg' => QrImage::svg($shown->qr_payload),
                'barcode' => QrImage::code128PngDataUri($shown->short_code),
            ] : null,
            'recent' => Ticket::with('attendee:id,first_name,last_name', 'seatGroup:id,name')->where('event_id', $event->id)->where('is_walkin', true)
                ->latest('issued_at')->limit(10)->get()
                ->map(fn ($t) => ['id' => $t->id, 'short_code' => $t->short_code, 'name' => $t->attendee->first_name.' '.$t->attendee->last_name,
                    'seat_group' => $t->seatGroup->name, 'seat' => $t->seat_label, 'issued_at' => $t->issued_at, 'status' => $t->status]),
            'event' => $event->only(['id', 'name', 'slug']),
            'seatGroups' => $event->seatGroups()->where('allow_walkin', true)->where('status', 'active')
                ->orderBy('sort_order')->get(['id', 'name', 'capacity', 'allocated_count', 'numbered']),
            'printer' => ['host' => config('ems.kiosk.printer_host'), 'port' => config('ems.kiosk.printer_port')],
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
            return back()->with('error', 'That zone is full.');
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

        if ($request->query('mode') === 'html') {
            // Receipt-style page for browser printing (80 mm thermal or A4), prints itself on open.
            $ticket->load('attendee', 'event', 'seatGroup', 'assignedGate');

            return response()->view('pdf.receipt', [
                'ticket' => $ticket,
                'qrSvg' => QrImage::svg($ticket->qr_payload),
                'barcode' => QrImage::code128PngDataUri($ticket->short_code),
                'tz' => config('ems.display_timezone'),
            ]);
        }

        return $pdf->render($ticket, 'ticket')->stream("walkin-{$ticket->short_code}.pdf");
    }

    /** @return true|string true on success, otherwise an error message for staff */
    private function printEscPos(Event $event, Ticket $ticket): bool|string
    {
        $host = config('ems.kiosk.printer_host');
        if (empty($host)) {
            return 'No thermal printer configured (Configuration → System settings) — use "Print PDF" instead.';
        }
        try {
            app(EscPosTicketPrinter::class)->print($ticket, null, $host, (int) config('ems.kiosk.printer_port', 9100));

            return true;
        } catch (Throwable $e) {
            return 'Printer error: '.$e->getMessage();
        }
    }
}
