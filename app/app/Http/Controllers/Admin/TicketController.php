<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Tickets\TicketService;
use App\Exceptions\CapacityExceeded;
use App\Http\Controllers\Controller;
use App\Jobs\DeliverTicketCredential;
use App\Models\Event;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Services\AuditLogger;
use App\Services\Credentials\TicketPdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TicketController extends Controller
{
    public function status(Request $request, Event $event, Ticket $ticket, TicketService $tickets)
    {
        $this->guard($request, $event, $ticket);
        $data = $request->validate([
            'status' => ['required', Rule::in(['cancelled', 'refunded', 'voided', 'revoked', 'transferred'])],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $tickets->changeStatus($ticket, $data['status'], $data['reason']);

        return back()->with('success', "Ticket {$ticket->short_code} is now {$data['status']}. Scanners receive this on their next sync.");
    }

    public function reissue(Request $request, Event $event, Ticket $ticket, TicketService $tickets)
    {
        $this->guard($request, $event, $ticket);
        $tickets->reissue($ticket, $request->input('reason', 'reissued by staff'));
        DeliverTicketCredential::queueFor($ticket->load('attendee'));

        return back()->with('success', 'New QR issued and sent. The previous QR will be rejected.');
    }

    public function resend(Request $request, Event $event, Ticket $ticket, AuditLogger $audit)
    {
        $this->guard($request, $event, $ticket);
        $channels = $request->validate(['channels' => ['required', 'array'], 'channels.*' => [Rule::in(['sms', 'email'])]])['channels'];
        $sent = DeliverTicketCredential::queueFor($ticket->load('attendee'), $channels);
        $audit->log('ticket.resent', $ticket, [], ['channels' => $channels]);

        return back()->with('success', count($sent) ? 'Ticket queued for delivery.' : 'No phone/email on file for the chosen channel.');
    }

    public function move(Request $request, Event $event, Ticket $ticket, TicketService $tickets)
    {
        $this->guard($request, $event, $ticket);
        $data = $request->validate([
            'seat_group_id' => ['required', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        try {
            $tickets->moveSeatGroup($ticket, SeatGroup::findOrFail($data['seat_group_id']), $data['reason']);
        } catch (CapacityExceeded) {
            return back()->with('error', 'That zone is full.');
        }
        DeliverTicketCredential::queueFor($ticket->load('attendee'));

        return back()->with('success', 'Moved to the other zone; a new QR (and seat, if numbered) was issued and sent.');
    }

    public function pdf(Request $request, Event $event, Ticket $ticket, TicketPdf $pdf, AuditLogger $audit)
    {
        abort_unless($request->user()->can('tickets.manage') && $ticket->event_id === $event->id, 403);
        $format = in_array($request->query('format'), array_keys(TicketPdf::FORMATS), true) ? $request->query('format') : 'ticket';
        $audit->log('ticket.printed', $ticket, [], ['format' => $format]);

        return $pdf->render($ticket, $format)->download("{$ticket->short_code}-{$format}.pdf");
    }

    /** Batch print (e.g. all tickets of a seat group) — capped to keep PDFs manageable. */
    public function batchPdf(Request $request, Event $event, TicketPdf $pdf, AuditLogger $audit)
    {
        abort_unless($request->user()->can('tickets.manage'), 403);
        $data = $request->validate([
            'seat_group_id' => ['nullable', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)],
            'registration_id' => ['nullable', 'string'],
            'format' => ['nullable', Rule::in(array_keys(TicketPdf::FORMATS))],
        ]);
        $tickets = Ticket::where('event_id', $event->id)->where('status', 'active')
            ->when($data['seat_group_id'] ?? null, fn ($q, $v) => $q->where('seat_group_id', $v))
            ->when($data['registration_id'] ?? null, fn ($q, $v) => $q->whereHas('attendee', fn ($a) => $a->where('registration_id', $v)))
            ->orderBy('id')->limit(500)->get();
        $audit->log('tickets.batch_printed', $event, [], ['count' => $tickets->count(), 'filters' => $data], null, $event->id);

        return $pdf->render($tickets, $data['format'] ?? 'ticket')->download("tickets-{$event->slug}.pdf");
    }

    private function guard(Request $request, Event $event, Ticket $ticket): void
    {
        abort_unless($request->user()->can('tickets.manage') && $ticket->event_id === $event->id, 403);
    }
}
