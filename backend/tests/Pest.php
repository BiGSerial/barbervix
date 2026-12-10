<?php

use App\Actions\Organizations\CreateOrganization;
use App\Domain\Access\SystemRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

/** Origem da SPA, necessária para autenticação por sessão (Sanctum stateful). */
const SPA = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];

/**
 * Cria organização + proprietário (senha conhecida, sem troca obrigatória).
 *
 * @return array{org: Organization, owner: User}
 */
function makeOrganization(string $name = 'Barbearia Teste', ?string $ownerEmail = null): array
{
    $result = app(CreateOrganization::class)($name, 'Dono', $ownerEmail ?? fake()->unique()->safeEmail());
    $result['owner']->forceFill(['password' => 'Senha12345', 'must_change_password' => false])->save();

    return ['org' => $result['organization'], 'owner' => $result['owner']];
}

/** Executa $callback dentro do contexto da organização (como um job/command faria). */
function inOrg(Organization $org, callable $callback): mixed
{
    $context = app(TenantContext::class);
    $context->set($org, null);

    try {
        return Tenancy::run($org, $callback);
    } finally {
        $context->clear();
    }
}

function makeUnit(Organization $org, string $name = 'Centro'): Unit
{
    return inOrg($org, fn () => Unit::create(['name' => $name, 'timezone' => 'America/Sao_Paulo']));
}

/** @param  list<Unit>  $units */
function makeMember(Organization $org, SystemRole $role, bool $allUnits = true, array $units = []): User
{
    return inOrg($org, function () use ($role, $allUnits, $units) {
        $user = User::create([
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'Senha12345',
            'status' => User::STATUS_ACTIVE,
        ]);
        $membership = Membership::create([
            'user_id' => $user->id,
            'role_id' => Role::query()->where('key', $role->value)->value('id'),
            'all_units' => $allUnits,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        $membership->units()->sync(array_map(fn (Unit $u) => $u->id, $units));

        return $user;
    });
}

function membershipOf(User $user, Organization $org): Membership
{
    return Membership::query()->withoutGlobalScope('organization')
        ->where('organization_id', $org->id)->where('user_id', $user->id)->firstOrFail();
}

function roleId(Organization $org, SystemRole $role): string
{
    return Role::query()->withoutGlobalScope('organization')
        ->where('organization_id', $org->id)->where('key', $role->value)->value('id');
}

function api(Organization $org, string $path = ''): string
{
    return "/api/v1/organizations/{$org->id}".$path;
}

require_once __DIR__.'/Helpers/agenda.php';
require_once __DIR__.'/Helpers/cash.php';
require_once __DIR__.'/Helpers/offline.php';
require_once __DIR__.'/Helpers/commission.php';
require_once __DIR__.'/Helpers/queue.php';
require_once __DIR__.'/Helpers/nfse.php';
