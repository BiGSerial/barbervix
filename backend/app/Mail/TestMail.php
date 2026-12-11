<?php

namespace App\Mail;

/** Envio de teste da configuração de e-mail (barbervix:email-teste). */
final class TestMail extends TransactionalMail
{
    protected function subjectLine(): string
    {
        return 'Teste de envio do BarberVix';
    }

    protected function body(): array
    {
        return [
            'title' => 'O envio de e-mail está funcionando',
            'paragraphs' => ['Se você recebeu esta mensagem, o servidor de e-mail do BarberVix está configurado e entregando.', 'Confira também se ela não caiu no spam: se caiu, revise SPF, DKIM e DMARC do domínio remetente.'],
        ];
    }
}
