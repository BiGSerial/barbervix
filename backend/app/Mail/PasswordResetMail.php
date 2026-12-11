<?php

namespace App\Mail;

/** Link para criar uma senha nova (1.37). Vale 60 minutos e uma vez só. */
final class PasswordResetMail extends TransactionalMail
{
    public function __construct(public readonly string $firstName, public readonly string $link, ?MailBrand $brand = null)
    {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return 'Crie uma nova senha';
    }

    protected function body(): array
    {
        return [
            'title' => "Olá, {$this->firstName}!",
            'paragraphs' => ['Recebemos um pedido para criar uma nova senha para a sua conta no BarberVix.', 'O link vale por 60 minutos e só funciona uma vez. Sua senha atual continua valendo até você criar a nova.'],
            'action' => ['label' => 'Criar nova senha', 'url' => $this->link],
            'note' => 'Se não foi você quem pediu, ignore este e-mail. Ninguém consegue trocar sua senha sem este link.',
        ];
    }
}
