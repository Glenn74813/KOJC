<?php

namespace App\Mail;

use App\Models\Ticket;
use App\Services\Credentials\QrImage;
use App\Services\Credentials\TicketPdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TicketMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Ticket $ticket) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your ticket – {$this->ticket->event->name}");
    }

    public function content(): Content
    {
        $this->ticket->loadMissing(['attendee', 'event', 'seatGroup', 'assignedGate']);

        return new Content(view: 'mail.ticket', with: [
            'ticket' => $this->ticket,
            'qr' => QrImage::pngDataUri($this->ticket->qr_payload, 5),
            'tz' => config('ems.display_timezone'),
        ]);
    }

    public function attachments(): array
    {
        $pdf = app(TicketPdf::class)->render($this->ticket)->output();

        return [Attachment::fromData(fn () => $pdf, "ticket-{$this->ticket->short_code}.pdf")->withMime('application/pdf')];
    }
}
