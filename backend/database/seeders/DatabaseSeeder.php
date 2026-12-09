<?php

namespace Database\Seeders;

use App\Actions\Demo\RestoreDemo;
use App\Actions\Organizations\CreateOrganization;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Dados de DEMONSTRAÇÃO para desenvolvimento local. Nunca rodar em produção.
 * A barbearia é de demonstração (S4): o cenário é relativo a hoje e pode ser restaurado pela tela.
 * Logins (senha demo12345): dono@, recepcao@ e joao@demo.barbervix.local; vixforge@ (painel Vixforge, S3)
 */
class DatabaseSeeder extends Seeder
{
    public function run(CreateOrganization $create, RestoreDemo $restore): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Seeder de demonstração não roda em produção.');
        }

        if (Organization::query()->where('slug', 'barbearia-demo')->exists()) {
            $this->command->info('Organização de demonstração já existe; para recomeçar, use "Restaurar demonstração".');

            return;
        }

        $result = $create('Barbearia Demo', 'Dono Demo', 'dono@demo.barbervix.local', 'barbearia-demo', demo: true);
        /** @var User $owner */
        $owner = $result['owner'];
        $owner->forceFill(['password' => 'demo12345', 'must_change_password' => false])->save();

        // Painel Vixforge (S3): conta de demonstração da plataforma, sem vínculo com barbearia.
        $platform = User::findByEmail('vixforge@demo.barbervix.local')
            ?? User::create(['name' => 'Equipe Vixforge', 'email' => 'vixforge@demo.barbervix.local', 'password' => 'demo12345', 'status' => User::STATUS_ACTIVE]);
        Tenancy::centralDb()->table('platform_admins')->insertOrIgnore(['user_id' => $platform->id, 'granted_at' => now()]);

        if (! Tenancy::enabled()) {
            $restore($result['organization']->refresh(), $owner); // com bancos separados, o job já fez
        }
        $this->command->info('Barbearia de demonstração pronta.');
    }
}
