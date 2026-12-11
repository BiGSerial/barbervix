<?php

namespace App\Mail;

/** Para o profissional: a barbearia aceitou ou não o pedido para entrar na equipe (1.37). */
final class JoinRequestDecidedMail extends TransactionalMail
{
    public function __construct(public readonly string $firstName, public readonly string $organizationName, public readonly bool $accepted, public readonly string $link, MailBrand $brand)
    {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return $this->accepted ? "Você entrou na equipe da {$this->organizationName}" : "Resposta da {$this->organizationName}";
    }

    protected function body(): array
    {
        return $this->accepted ? [
            'title' => "Bem-vindo(a) à equipe, {$this->firstName}!",
            'paragraphs' => ["A {$this->organizationName} aceitou seu pedido. Ela já aparece para você ao entrar no BarberVix."],
            'action' => ['label' => 'Entrar', 'url' => $this->link],
        ] : [
            'title' => "Olá, {$this->firstName}",
            'paragraphs' => ["A {$this->organizationName} não aceitou o pedido para entrar na equipe agora.", 'Sua conta continua valendo: você pode pedir para entrar em outra barbearia ou receber convites.'],
        ];
    }
}
