<?php

namespace App\Mail;

/**
 * A BarberVix criou a barbearia e esta pessoa é a proprietária (P2). Conta nova: link para criar a
 * senha (uso único, 72 horas). Conta que já existia: link para entrar pelo endereço da barbearia.
 * Nenhuma senha viaja por e-mail.
 */
final class OwnerWelcomeMail extends TransactionalMail
{
    public function __construct(
        public readonly string $firstName,
        public readonly string $organizationName,
        public readonly string $address,
        public readonly string $link,
        public readonly bool $newAccount,
        MailBrand $brand,
    ) {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return "{$this->organizationName} já está no BarberVix";
    }

    protected function body(): array
    {
        return [
            'title' => "Olá, {$this->firstName}!",
            'paragraphs' => [
                "A BarberVix criou o espaço da {$this->organizationName} e você é a pessoa responsável por ele.",
                "O endereço da barbearia é {$this->address}. Por ele você e a sua equipe entram no sistema.",
                $this->newAccount
                    ? 'Para começar, crie a sua senha. O link vale por 72 horas e só funciona uma vez.'
                    : 'Você já tem conta: entre com o seu e-mail e a sua senha de sempre.',
            ],
            'action' => ['label' => $this->newAccount ? 'Criar minha senha' : 'Entrar na barbearia', 'url' => $this->link],
            'note' => 'Não esperava este e-mail? Responda para a equipe BarberVix antes de usar o link.',
        ];
    }
}
