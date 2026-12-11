<?php

namespace App\Mail;

/** Para a gerência: um profissional pediu para entrar na equipe (1.37). Só o nome dele. */
final class JoinRequestReceivedMail extends TransactionalMail
{
    public function __construct(public readonly string $professionalName, public readonly string $organizationName, public readonly string $link, MailBrand $brand)
    {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return "{$this->professionalName} pediu para entrar na equipe";
    }

    protected function body(): array
    {
        return [
            'title' => 'Pedido para entrar na equipe',
            'paragraphs' => ["{$this->professionalName} pediu para fazer parte da equipe da {$this->organizationName} no BarberVix.", 'Você escolhe o perfil e as unidades ao aceitar. Até lá, ele não vê nada da barbearia.'],
            'action' => ['label' => 'Ver o pedido', 'url' => $this->link],
        ];
    }
}
