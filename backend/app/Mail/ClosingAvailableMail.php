<?php

namespace App\Mail;

/** Aviso ao contador (1.30): mês disponível para conferência. Sem anexos e sem dados pessoais. */
final class ClosingAvailableMail extends TransactionalMail
{
    public function __construct(
        public readonly string $organizationName,
        public readonly string $scopeLabel,
        public readonly string $monthLabel,
        public readonly string $link,
    ) {
        parent::__construct();
    }

    protected function subjectLine(): string
    {
        return "{$this->organizationName}: {$this->monthLabel} disponível para conferência";
    }

    protected function body(): array
    {
        return [
            'title' => "{$this->monthLabel} disponível para conferência",
            'paragraphs' => [
                "A {$this->organizationName} encerrou e disponibilizou o mês {$this->monthLabel} ({$this->scopeLabel}) para a sua conferência no BarberVix.",
                'Os relatórios e documentos ficam no sistema, com acesso pelo seu login. Nada é enviado anexo por e-mail.',
            ],
            'action' => ['label' => 'Abrir a contabilidade', 'url' => $this->link],
        ];
    }
}
