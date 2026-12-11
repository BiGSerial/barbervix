<?php

namespace App\Mail;

/** Link para o cliente entrar na área dele, sem senha (1.37). Vale 15 minutos e uma vez só. */
final class ClientLoginMail extends TransactionalMail
{
    public function __construct(public readonly string $firstName, public readonly string $organizationName, public readonly string $link, MailBrand $brand)
    {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return "Seu link para entrar na {$this->organizationName}";
    }

    protected function body(): array
    {
        return [
            'title' => "Olá, {$this->firstName}!",
            'paragraphs' => ["Use o botão abaixo para ver seus horários na {$this->organizationName}.", 'O link vale por 15 minutos e só funciona uma vez.'],
            'action' => ['label' => 'Entrar na minha área', 'url' => $this->link],
            'note' => 'Se não foi você quem pediu, ignore este e-mail.',
        ];
    }
}
