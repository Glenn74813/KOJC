<?php

namespace App\Services\Printing;

use App\Models\Ticket;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\PrintConnectors\PrintConnector;
use Mike42\Escpos\Printer;

/** Prints walk-in tickets on 58/80 mm ESC/POS thermal printers (network/raw TCP 9100). */
class EscPosTicketPrinter
{
    public function print(Ticket $ticket, ?PrintConnector $connector = null, ?string $host = null, int $port = 9100): void
    {
        $ticket->loadMissing(['attendee', 'event', 'seatGroup', 'assignedGate']);
        $connector ??= new NetworkPrintConnector($host, $port, 5);
        $p = new Printer($connector);
        try {
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->setEmphasis(true);
            $p->text($ticket->event->name."\n");
            $p->setEmphasis(false);
            $p->text($ticket->event->starts_at->timezone(config('ems.display_timezone'))->format('M j, Y g:i A')."\n\n");
            $p->qrCode($ticket->qr_payload, Printer::QR_ECLEVEL_M, 6);
            $p->feed();
            $p->setTextSize(2, 2);
            $p->text($ticket->seatGroup->name."\n");
            $p->text(($ticket->seat_label ? 'Seat '.$ticket->seat_label : 'Free seating')."\n");
            $p->setTextSize(1, 1);
            if ($ticket->assignedGate) {
                $p->text('Enter at: '.$ticket->assignedGate->gate_code.' - '.$ticket->assignedGate->name."\n");
            }
            $p->text($ticket->attendee->first_name.' '.$ticket->attendee->last_name."\n");
            $p->text('Code: '.$ticket->short_code."\n");
            $p->setBarcodeHeight(60);
            $p->barcode('{B'.$ticket->short_code, Printer::BARCODE_CODE128);
            $p->feed(3);
            $p->cut();
        } finally {
            $p->close();
        }
    }
}
