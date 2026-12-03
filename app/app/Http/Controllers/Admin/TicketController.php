<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Tickets\TicketService;
use App\Actions\Tickets\TicketTransfers;
use App\Exceptions\CapacityExceeded;
use App\Http\Controllers\Controller;
use App\Jobs\DeliverTicketCredential;
use App\Jobs\TransferTickets;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Services\AuditLogger;
use App\Services\Credentials\TicketPdf;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TicketController extends Controller
{
    public function status(Request $request, Event $event, Ticket $ticket, TicketService $tickets)
    {
        $this->guard($request, $event, $ticket);
        $data = $request->validate([
            'status' => ['required', Rule::in(['cancelled', 'refunded', 'voided', 'revoked', 'transferred'])],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $tickets->lastHandOver = null;
        $tickets->changeStatus($ticket, $data['status'], $data['reason']);
        $message = "Ticket {$ticket->short_code} is now {$data['status']}. Scanners receive this on their next sync.";
        if ($h = $tickets->lastHandOver) {
            $message .= " The group ticket now belongs to {$h['name']}"
                .($h['sent_to'] ? " and will be sent to {$h['sent_to']} in 2 minutes." : ', who has no phone or email: print it from this registration (PDF).');
        }

        return back()->with('success', $message);
    }

    public function reissue(Request $request, Event $event, Ticket $ticket, TicketService $tickets)
    {
        $this->guard($request, $event, $ticket);
        $tickets->reissue($ticket, $request->input('reason', 'reissued by staff'));
        $sent = DeliverTicketCredential::queueFor($ticket->load('attendee'), includeGroupMembers: true);

        return back()->with('success', 'New QR issued'.($sent ? ' and sent' : ' (no phone or email to send it to: print it)').'. The previous QR will be rejected.');
    }

    public function resend(Request $request, Event $event, Ticket $ticket, AuditLogger $audit)
    {
        $this->guard($request, $event, $ticket);
        $channels = $request->validate(['channels' => ['required', 'array'], 'channels.*' => [Rule::in(['sms', 'email'])]])['channels'];
        $sent = DeliverTicketCredential::queueFor($ticket->load('attendee'), $channels, includeGroupMembers: true);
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
        $sent = DeliverTicketCredential::queueFor($ticket->load('attendee'));

        return back()->with('success', 'Moved to the other zone with a new seat (if numbered). '.($sent
            ? 'The new QR was sent.'
            : (DeliverTicketCredential::isGroupMember($ticket) ? 'This person is in a group: the group ticket stays the same.' : 'No phone or email to send the new QR to: print it.')));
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

    /** Event -> Registrations -> Tickets: every ticket with its zone, seat and gate; filter by zone and search. */
    public function index(Request $request, Event $event)
    {
        abort_unless($request->user()->can('registrations.view'), 403);
        $zoneId = $request->query('zone');
        $status = $request->query('status', 'active');
        $q = trim((string) $request->query('q'));
        $tickets = $this->filtered($event, $zoneId, $status, $q)
            ->with(['attendee:id,first_name,last_name,registration_id', 'attendee.registration:id,reference_code', 'seatGroup:id,name,code', 'assignedGate:id,gate_code,name'])
            ->orderBy('seat_group_id')->orderByRaw('seat_label IS NULL')->orderBy('seat_label')->orderBy('issued_at')
            ->paginate(50)->withQueryString()
            ->through(fn (Ticket $t) => [
                'id' => $t->id, 'short_code' => $t->short_code, 'status' => $t->status, 'seat' => $t->seat_label,
                'name' => trim(($t->attendee?->first_name ?? '').' '.($t->attendee?->last_name ?? '')),
                'registration_id' => $t->attendee?->registration_id, 'reference' => $t->attendee?->registration?->reference_code,
                'zone' => $t->seatGroup?->name, 'zone_id' => $t->seat_group_id,
                'gate' => $t->assignedGate ? $t->assignedGate->gate_code.' – '.$t->assignedGate->name : null,
            ]);
        $counts = Ticket::where('event_id', $event->id)->where('status', 'active')->selectRaw('seat_group_id, COUNT(*) n')->groupBy('seat_group_id')->pluck('n', 'seat_group_id');

        return Inertia::render('events/tickets', [
            'event' => $event->only(['id', 'name', 'slug']),
            'tickets' => $tickets,
            'filters' => ['zone' => $zoneId, 'status' => $status, 'q' => $q],
            'zones' => $event->seatGroups()->get(['id', 'code', 'name', 'capacity', 'allocated_count', 'numbered', 'status', 'venue_zone_id'])
                ->map(fn (SeatGroup $g) => $g->only(['id', 'code', 'name', 'capacity', 'allocated_count', 'numbered', 'status']) + [
                    'tickets' => (int) ($counts[$g->id] ?? 0),
                    'gates' => EventGate::where('event_id', $event->id)->where('venue_zone_id', $g->venue_zone_id)->where('status', 'active')
                        ->whereIn('gate_type', ['entry', 'entry_exit'])->orderBy('sort_order')->get(['id', 'gate_code', 'name']),
                ]),
            'canManage' => $request->user()->can('tickets.manage'),
        ]);
    }

    /** Move the selected tickets, or every active ticket of a zone, to another zone. */
    public function bulkMove(Request $request, Event $event, TicketTransfers $transfers)
    {
        abort_unless($request->user()->can('tickets.manage'), 403);
        $data = $this->bulkData($request, $event, ['to_zone_id' => ['required', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)->where('status', 'active')]]);
        $ids = $this->selection($event, $data);
        $to = SeatGroup::findOrFail($data['to_zone_id']);
        if ($ids->isEmpty()) {
            return back()->with('error', 'No active tickets selected.');
        }
        if ($ids->count() > self::BACKGROUND) {
            $left = $to->capacity - $to->allocated_count;
            if ($ids->count() > $left) {
                return back()->with('error', "{$to->name} has only ".number_format(max(0, $left)).' seats left; '.number_format($ids->count()).' tickets were selected.');
            }
            TransferTickets::dispatch('move', $ids->all(), $to->id, $data['reason'], (bool) ($data['notify'] ?? false), $request->user()->id);

            return back()->with('success', 'Moving '.number_format($ids->count())." tickets to {$to->name} in the background. Refresh in a minute; the audit log records when it is done.");
        }
        try {
            $n = $transfers->move($ids, $to, $data['reason'], (bool) ($data['notify'] ?? false));
        } catch (CapacityExceeded $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', number_format($n)." ticket(s) moved to {$to->name}: new QR codes".($to->numbered ? ' and seats' : '').' issued'.(! empty($data['notify']) ? ' and sent' : '').'.');
    }

    /** Print another gate (of the same zone) on the selected tickets, or on every active ticket of a zone. */
    public function bulkGate(Request $request, Event $event, TicketTransfers $transfers)
    {
        abort_unless($request->user()->can('tickets.manage'), 403);
        $data = $this->bulkData($request, $event, ['gate_id' => ['required', Rule::exists('event_gates', 'id')->where('event_id', $event->id)]]);
        $ids = $this->selection($event, $data);
        $gate = EventGate::findOrFail($data['gate_id']);
        if ($ids->isEmpty()) {
            return back()->with('error', 'No active tickets selected.');
        }
        if ($ids->count() > self::BACKGROUND) {
            TransferTickets::dispatch('gate', $ids->all(), $gate->id, $data['reason'], (bool) ($data['notify'] ?? false), $request->user()->id);

            return back()->with('success', 'Changing the gate of '.number_format($ids->count()).' tickets in the background. Refresh in a minute.');
        }
        try {
            $n = $transfers->setGate($ids, $gate, $data['reason'], (bool) ($data['notify'] ?? false));
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', number_format($n)." ticket(s) now show gate {$gate->gate_code}".(! empty($data['notify']) ? '; updated tickets sent.' : '.'));
    }

    private const BACKGROUND = 300; // more tickets than this are handled by a queued job

    private function bulkData(Request $request, Event $event, array $target): array
    {
        return $request->validate($target + [
            'scope' => ['required', Rule::in(['selected', 'zone'])],
            'ticket_ids' => ['required_if:scope,selected', 'array', 'max:5000'],
            'ticket_ids.*' => ['string'],
            'zone_id' => ['required_if:scope,zone', 'nullable', Rule::exists('seat_groups', 'id')->where('event_id', $event->id)],
            'reason' => ['required', 'string', 'max:500'],
            'notify' => ['boolean'],
        ], ['reason.required' => 'Give a reason; it is recorded in the audit log.']);
    }

    /** @return Collection<int, string> active ticket ids of this event */
    private function selection(Event $event, array $data)
    {
        return Ticket::where('event_id', $event->id)->where('status', 'active')
            ->when($data['scope'] === 'zone', fn ($q) => $q->where('seat_group_id', $data['zone_id']))
            ->when($data['scope'] === 'selected', fn ($q) => $q->whereIn('id', $data['ticket_ids'] ?? []))
            ->pluck('id');
    }

    private function filtered(Event $event, ?string $zoneId, ?string $status, string $q)
    {
        return Ticket::where('event_id', $event->id)
            ->when($zoneId, fn ($w) => $w->where('seat_group_id', $zoneId))
            ->when($status && $status !== 'all', fn ($w) => $w->where('status', $status))
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('short_code', strtoupper($q))->orWhere('seat_label', strtoupper($q))
                ->orWhereHas('attendee', fn ($a) => $a->where('search_name', 'like', '%'.Str::lower($q).'%'))
                ->orWhereHas('attendee.registration', fn ($r) => $r->where('reference_code', strtoupper($q)))));
    }

    private function guard(Request $request, Event $event, Ticket $ticket): void
    {
        abort_unless($request->user()->can('tickets.manage') && $ticket->event_id === $event->id, 403);
    }
}
