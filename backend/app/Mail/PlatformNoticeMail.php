<?php

namespace App\Mail;

/** Aviso para a equipe da Vixforge (1.37): novo pedido de cadastro de barbearia. Sem dados pessoais. */
final class PlatformNoticeMail extends TransactionalMail
{
    public function __construct(public readonly string $organizationName, public readonly string $link)
    {
        parent::__construct();
    }

    protected function subjectLine(): string
    {
        return "Novo pedido de cadastro: {$this->organizationName}";
    }

    protected function body(): array
    {
        return [
            'title' => 'Novo pedido de cadastro de barbearia',
            'paragraphs' => ["Chegou um pedido para cadastrar a {$this->organizationName}. Confira e aprove no painel."],
            'action' => ['label' => 'Abrir o painel', 'url' => $this->link],
        ];
    }
}
