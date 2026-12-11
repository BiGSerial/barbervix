<?php

namespace App\Mail;

/**
 * Alguém tentou criar conta com um e-mail que já tem conta (1.37). A tela responde igual nos dois
 * casos (sem revelar quem tem conta); só o dono do e-mail fica sabendo, por aqui.
 */
final class AccountExistsMail extends TransactionalMail
{
    public function __construct(public readonly string $loginLink, public readonly string $resetLink, ?MailBrand $brand = null)
    {
        parent::__construct($brand);
    }

    protected function subjectLine(): string
    {
        return 'Você já tem conta no BarberVix';
    }

    protected function body(): array
    {
        return [
            'title' => 'Você já tem conta no BarberVix',
            'paragraphs' => ['Recebemos um pedido para criar conta com este e-mail, mas ele já tem uma. Entre com a sua senha.', "Esqueceu a senha? Crie uma nova aqui: {$this->resetLink}"],
            'action' => ['label' => 'Entrar', 'url' => $this->loginLink],
            'note' => 'Se não foi você, ignore este e-mail. Nada foi alterado na sua conta.',
        ];
    }
}
