<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso ao contador (1.30): mês disponível para conferência. Sem anexos e sem dados pessoais. */
final class ClosingAvailableMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $organizationName,
        public readonly string $scopeLabel,
        public readonly string $monthLabel,
        public readonly string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->organizationName}: {$this->monthLabel} disponível para conferência");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.closing-available', text: 'mail.closing-available-text');
    }
}
