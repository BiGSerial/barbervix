<?php

namespace App\Mail;

/** Cliente se cadastrou pela página da barbearia (1.37): confirma o e-mail. Marca da barbearia. */
final class ClientSignupMail extends TransactionalMail
{
    public function __construct(public readonly string $firstName, public readonly string $organizationName, public readonly string $link, MailBrand $brand)
    {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return "Confirme seu cadastro na {$this->organizationName}";
    }

    protected function body(): array
    {
        return [
            'title' => "Olá, {$this->firstName}!",
            'paragraphs' => ["Confirme seu e-mail para concluir o cadastro na {$this->organizationName}.", 'O link vale por 48 horas e só funciona uma vez.'],
            'action' => ['label' => 'Confirmar cadastro', 'url' => $this->link],
            'note' => 'Se não foi você, ignore este e-mail: sem a confirmação, nenhum cadastro é feito.',
        ];
    }
}
