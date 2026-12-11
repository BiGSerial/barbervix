<?php

namespace App\Mail;

/** Confirmação do e-mail para criar a conta no BarberVix (1.37). */
final class AccountSignupMail extends TransactionalMail
{
    public function __construct(public readonly string $firstName, public readonly string $link, ?MailBrand $brand = null)
    {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return 'Confirme seu e-mail para criar a conta no BarberVix';
    }

    protected function body(): array
    {
        return [
            'title' => "Olá, {$this->firstName}!",
            'paragraphs' => ['Falta só um passo: confirme que este e-mail é seu para criar a conta no BarberVix.', 'O link vale por 24 horas e só funciona uma vez.'],
            'action' => ['label' => 'Confirmar e criar a conta', 'url' => $this->link],
            'note' => 'Se não foi você quem pediu, ignore este e-mail: nenhuma conta é criada sem a confirmação.',
        ];
    }
}
