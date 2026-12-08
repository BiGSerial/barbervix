<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Carbon;

/** E-mail do convite de equipe (C6): barbearia, perfil, validade e link. Nada além disso. */
final class MemberInvitationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $organizationName,
        public readonly string $roleName,
        public readonly string $inviteeName,
        public readonly string $link,
        public readonly Carbon $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Convite para a equipe da {$this->organizationName}");
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.member-invitation',
            text: 'mail.member-invitation-text',
            with: ['expires' => $this->expiresAt->copy()->setTimezone('America/Sao_Paulo')->format('d/m/Y')],
        );
    }
}
