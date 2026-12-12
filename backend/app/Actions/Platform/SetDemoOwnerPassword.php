<?php

namespace App\Actions\Platform;

use App\Domain\Access\SystemRole;
use App\Domain\Demo\DemoScenario;
use App\Exceptions\BusinessRuleException;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Support\Platform\PlatformAdmin;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * 1.38 (D10, D11): acessos da demonstração. O painel só define a senha do dono quando a conta é
 * exclusivamente de demonstração: nunca a de uma pessoa real.
 */
final class SetDemoOwnerPassword
{
    public function __invoke(User $actor, Organization $organization, string $password): User
    {
        $owner = $this->owner($organization);
        $this->assertDemoOnly($owner);

        return Tenancy::centralDb()->transaction(function () use ($actor, $organization, $owner, $password) {
            $user = User::query()->lockForUpdate()->findOrFail($owner->id);
            $user->forceFill(['password' => $password, 'must_change_password' => false])->save();
            $user->tokens()->delete();
            PlatformAdmin::audit($actor, 'platform.demo_owner_password_set', $organization->id, []);

            return $user;
        });
    }

    /**
     * D11: e-mails de acesso da demonstração (dono e equipe fictícia). Só de barbearia demo.
     *
     * @return array{owner: array{name: string, email: string, password_settable: bool}|null, staff: list<array{name: string, email: string, role: string}>}
     */
    public function accesses(Organization $organization): array
    {
        if (! $organization->demo || ! Tenancy::available($organization)) {
            return ['owner' => null, 'staff' => []];
        }
        $rows = Tenancy::run($organization, fn () => DB::table('memberships as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $organization->id)->where('m.status', Membership::STATUS_ACTIVE)
            ->orderBy('m.created_at')->get(['m.user_id', 'r.key', 'r.name'])->all());
        $users = User::query()->whereIn('id', array_map(fn ($r) => $r->user_id, $rows))->get()->keyBy('id');
        $owner = null;
        $staff = [];
        foreach ($rows as $row) {
            $user = $users[$row->user_id] ?? null;
            if ($user === null) {
                continue;
            }
            if ($owner === null && $row->key === SystemRole::Owner->value) {
                $owner = ['name' => $user->name, 'email' => (string) $user->email, 'password_settable' => $this->isDemoOnly($user)];
            } elseif (str_ends_with((string) $user->email, '@'.DemoScenario::STAFF_DOMAIN)) {
                $staff[] = ['name' => $user->name, 'email' => (string) $user->email, 'role' => $row->name];
            }
        }

        return ['owner' => $owner, 'staff' => $staff];
    }

    private function owner(Organization $organization): User
    {
        DeleteOrganization::assertOpen($organization);
        if (! $organization->demo) {
            throw new BusinessRuleException('not_demo', 'Só a barbearia de demonstração tem a senha definida pelo painel.', 409);
        }
        $ownerId = Tenancy::run($organization, fn () => DB::table('memberships as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.organization_id', $organization->id)->where('r.key', SystemRole::Owner->value)->where('m.status', Membership::STATUS_ACTIVE)
            ->orderBy('m.created_at')->value('m.user_id'));

        return User::query()->whereKey((string) $ownerId)->first()
            ?? throw new BusinessRuleException('demo_without_owner', 'A demonstração está sem proprietário. Cadastre-a de novo pelo painel.', 409);
    }

    private function assertDemoOnly(User $user): void
    {
        if (! $this->isDemoOnly($user)) {
            throw new BusinessRuleException('demo_owner_shared', 'Esta conta também é usada fora da demonstração. Por segurança, a senha não é trocada pelo painel: a pessoa pode usar "Esqueci a senha".', 409);
        }
    }

    /** A conta só participa de barbearias de demonstração e não é da equipe BarberVix. */
    private function isDemoOnly(User $user): bool
    {
        if (PlatformAdmin::is($user)) {
            return false;
        }
        $orgIds = Tenancy::centralDb()->table('organization_user')->where('user_id', $user->id)->pluck('organization_id');

        return $orgIds->isNotEmpty() && ! Organization::query()->whereIn('id', $orgIds)->where('demo', false)->exists();
    }
}
