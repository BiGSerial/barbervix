<?php

namespace App\Console\Commands;

use App\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Redefinição de senha pelo suporte da plataforma (Etapa 1 ainda não envia e-mail).
 * Gera senha provisória, revoga tokens e exige troca no próximo acesso.
 */
final class ResetUserPassword extends Command
{
    protected $signature = 'barbervix:reset-password {email} {--reason= : Motivo (obrigatório, vai para a auditoria)}';

    protected $description = 'Gera senha provisória para um usuário da equipe.';

    public function handle(AuditLogger $audit): int
    {
        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('Informe --reason.');

            return self::FAILURE;
        }

        $user = User::findByEmail((string) $this->argument('email'));
        if (! $user) {
            $this->error('Usuário não encontrado.');

            return self::FAILURE;
        }

        $password = Str::password(12, symbols: false);

        DB::transaction(function () use ($user, $password, $audit, $reason) {
            $user->password = $password;
            $user->must_change_password = true;
            $user->save();
            $user->tokens()->delete();
            $audit->record('auth.password_reset_by_support', $user, null, ['reason' => $reason]);
        });

        $this->warn('Senha provisória (exibida só agora):');
        $this->line($password);

        return self::SUCCESS;
    }
}
