<?php

namespace App\Services\Credentials;

use App\Models\Ticket;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;

/** Printable tickets, ID badges and wristbands. */
class TicketPdf
{
    public const FORMATS = [
        'ticket' => [0, 0, 297.64, 419.53],   // A6 portrait
        'badge' => [0, 0, 243.0, 153.0],      // CR80 ID card, landscape
        'wristband' => [0, 0, 720.0, 72.0],   // 254 x 25 mm strip
    ];

    /** KJC logo as a data URI (dompdf and email clients cannot fetch /kjc-logo.png). */
    public static function logoDataUri(): string
    {
        return 'data:image/png;base64,'.base64_encode((string) file_get_contents(public_path('kjc-logo.png')));
    }

    /** @param Collection<int, Ticket>|Ticket $tickets */
    public function render(Collection|Ticket $tickets, string $format = 'ticket'): \Barryvdh\DomPDF\PDF
    {
        $tickets = $tickets instanceof Ticket ? new \Illuminate\Database\Eloquent\Collection([$tickets]) : $tickets;
        $tickets->loadMissing(['attendee', 'event', 'seatGroup', 'assignedGate', 'ticketType']);

        $items = $tickets->map(fn (Ticket $t) => [
            'ticket' => $t,
            'qr' => QrImage::pngDataUri($t->qr_payload, 4),
            'barcode' => QrImage::code128PngDataUri($t->short_code),
        ]);

        return Pdf::loadView("pdf.{$format}", ['items' => $items, 'tz' => config('ems.display_timezone'), 'logo' => self::logoDataUri()])
            ->setPaper(self::FORMATS[$format] ?? self::FORMATS['ticket']);
    }
}
