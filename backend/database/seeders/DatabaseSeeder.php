<?php

namespace Database\Seeders;

use App\Actions\Organizations\CreateOrganization;
use App\Actions\Units\SaveUnit;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Dados de DEMONSTRAÇÃO para desenvolvimento local. Nunca rodar em produção.
 * Login: dono@demo.barbervix.local / demo12345
 */
class DatabaseSeeder extends Seeder
{
    public function run(CreateOrganization $create, SaveUnit $saveUnit, TenantContext $context): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Seeder de demonstração não roda em produção.');
        }

        $result = $create('Barbearia Demo', 'Dono Demo', 'dono@demo.barbervix.local');

        /** @var User $owner */
        $owner = $result['owner'];
        $owner->forceFill(['password' => 'demo12345', 'must_change_password' => false])->save();

        $context->set($result['organization'], null);
        $saveUnit(null, [
            'name' => 'Centro',
            'timezone' => 'America/Sao_Paulo',
            'city' => 'Vitória',
            'state' => 'ES',
            'latitude' => -20.3194,
            'longitude' => -40.3378,
            'checkin_radius_m' => 150,
        ]);
        $context->clear();
    }
}
