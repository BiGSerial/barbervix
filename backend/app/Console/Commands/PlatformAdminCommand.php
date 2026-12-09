<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Tenancy;
use Illuminate\Console\Command;

/** Concede ou retira o acesso ao painel Vixforge (S3). Só por aqui, nunca por tela. */
final class PlatformAdminCommand extends Command
{
    protected $signature = 'barbervix:platform-admin {email} {--revoke : retirar o acesso}';

    protected $description = 'Concede ou retira o acesso de administrador da plataforma';

    public function handle(): int
    {
        $user = User::findByEmail((string) $this->argument('email'));
        if ($user === null) {
            $this->error('Conta não encontrada.');

            return self::FAILURE;
        }
        $table = Tenancy::centralDb()->table('platform_admins');
        if ($this->option('revoke')) {
            $table->where('user_id', $user->id)->delete();
            PlatformAdmin::audit(null, 'platform.admin_revoked', null, ['user_id' => $user->id]);
            $this->info('Acesso retirado.');
        } else {
            $table->insertOrIgnore(['user_id' => $user->id, 'granted_at' => now()]);
            PlatformAdmin::audit(null, 'platform.admin_granted', null, ['user_id' => $user->id]);
            $this->info('Acesso concedido.');
        }

        return self::SUCCESS;
    }
}
