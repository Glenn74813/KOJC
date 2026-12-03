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

    /** $greetName: the person the email goes to (a group member asking for the group's ticket), else the holder. */
    public function __construct(public Ticket $ticket, public ?string $greetName = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your ticket – {$this->ticket->event->name}");
    }

    public function content(): Content
    {
        $this->ticket->loadMissing(['attendee', 'event', 'seatGroup', 'assignedGate']);

        return new Content(view: 'mail.ticket', with: [
            'ticket' => $this->ticket,
            'greetName' => $this->greetName ?? $this->ticket->attendee->first_name,
            // Raw PNG bytes; the view embeds them as CID attachments (Gmail blocks data: URIs).
            'qrPng' => base64_decode(substr(QrImage::pngDataUri($this->ticket->qr_payload, 5), strlen('data:image/png;base64,'))),
            'barcodePng' => base64_decode(substr(QrImage::code128PngDataUri($this->ticket->short_code), strlen('data:image/png;base64,'))),
            'tz' => config('ems.display_timezone'),
            'logoPng' => (string) file_get_contents(public_path('kjc-logo.png')),
        ]);
    }

    public function attachments(): array
    {
        $pdf = app(TicketPdf::class)->render($this->ticket)->output();

        return [Attachment::fromData(fn () => $pdf, "ticket-{$this->ticket->short_code}.pdf")->withMime('application/pdf')];
    }
}
