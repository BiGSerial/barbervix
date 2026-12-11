<?php

namespace App\Mail;

use Illuminate\Support\Carbon;

/** E-mail do convite de equipe (C6): barbearia, perfil, validade e link. Nada além disso. */
final class MemberInvitationMail extends TransactionalMail
{
    public function __construct(
        public readonly string $organizationName,
        public readonly string $roleName,
        public readonly string $inviteeName,
        public readonly string $link,
        public readonly Carbon $expiresAt,
        ?MailBrand $brand = null,
    ) {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return "Convite para a equipe da {$this->organizationName}";
    }

    protected function body(): array
    {
        $expires = $this->expiresAt->copy()->setTimezone('America/Sao_Paulo')->format('d/m/Y');

        return [
            'title' => "Olá, {$this->inviteeName}!",
            'paragraphs' => [
                "A {$this->organizationName} convidou você para a equipe no BarberVix, com o perfil {$this->roleName}.",
                "O convite vale até {$expires}.",
            ],
            'action' => ['label' => 'Ver convite', 'url' => $this->link],
            'note' => 'Se você não esperava este convite, ignore este e-mail.',
        ];
    }
}
