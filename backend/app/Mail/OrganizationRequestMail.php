<?php

namespace App\Mail;

/** Pedido de cadastro da barbearia (1.37): recebido, aprovado ou não aprovado. */
final class OrganizationRequestMail extends TransactionalMail
{
    public const RECEIVED = 'received';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public function __construct(
        public readonly string $kind,
        public readonly string $firstName,
        public readonly string $organizationName,
        public readonly ?string $link = null,
        public readonly ?string $reason = null,
    ) {
        parent::__construct();
    }

    protected function subjectLine(): string
    {
        return match ($this->kind) {
            self::RECEIVED => "Recebemos o cadastro da {$this->organizationName}",
            self::APPROVED => "A {$this->organizationName} está pronta no BarberVix",
            default => "Sobre o cadastro da {$this->organizationName}",
        };
    }

    protected function body(): array
    {
        return match ($this->kind) {
            self::RECEIVED => [
                'title' => "Olá, {$this->firstName}!",
                'paragraphs' => ["Recebemos o pedido para cadastrar a {$this->organizationName} no BarberVix.", 'A equipe da Vixforge confere os dados e avisa você por e-mail. Você também acompanha pelo seu acesso.'],
            ],
            self::APPROVED => [
                'title' => 'Sua barbearia está pronta',
                'paragraphs' => ["A {$this->organizationName} foi aprovada. Entre com a sua conta para cadastrar unidades, serviços e a equipe."],
                'action' => $this->link === null ? null : ['label' => 'Entrar na barbearia', 'url' => $this->link],
            ],
            default => [
                'title' => "Olá, {$this->firstName}",
                'paragraphs' => array_values(array_filter([
                    "Não foi possível aprovar o cadastro da {$this->organizationName} agora.",
                    $this->reason === null ? null : "Motivo: {$this->reason}",
                    'Se quiser, faça um novo pedido pelo seu acesso, com os dados corrigidos.',
                ])),
            ],
        };
    }
}
