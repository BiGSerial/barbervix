<?php

namespace App\Console\Commands;

use App\Mail\TestMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Confere a configuração do e-mail transacional (1.37): envia na hora, sem passar pela fila. */
final class SendTestMail extends Command
{
    protected $signature = 'barbervix:email-teste {email : endereço que vai receber o teste}';

    protected $description = 'Envia um e-mail de teste com a configuração atual (MAIL_*)';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('E-mail inválido.');

            return self::FAILURE;
        }
        $this->line('Servidor: '.config('mail.default').' · Remetente: '.config('mail.from.address'));
        try {
            Mail::to($email)->sendNow(new TestMail);
        } catch (Throwable $e) {
            $this->error('Falhou: '.$e::class.'. Confira MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD e MAIL_SCHEME.');

            return self::FAILURE;
        }
        $this->info('Enviado. Confira a caixa de entrada (e o spam).');

        return self::SUCCESS;
    }
}
