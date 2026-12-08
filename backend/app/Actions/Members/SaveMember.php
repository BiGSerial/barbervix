<?php

namespace App\Actions\Members;

use App\Audit\AuditLogger;
use App\Domain\Access\SystemRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Membership;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cadastra ou altera o vínculo de um membro da equipe.
 *
 * Regras (docs/etapa-1/1.1-fundacao.md):
 *  - ninguém concede um papel com permissões que ele próprio não tem;
 *  - quem não tem acesso a todas as unidades só concede unidades que ele mesmo acessa;
 *  - ninguém altera o próprio vínculo;
 *  - ninguém altera vínculo de quem tem papel "maior" que o seu;
 *  - a organização nunca fica sem proprietário ativo.
 */
final class SaveMember
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{name: string, email: string, role_id: string, all_units: bool, unit_ids?: list<string>}  $data
     * @return array{membership: Membership, temporary_password: string|null}
     */
    public function create(array $data): array
    {
        $actor = $this->context->membership();
        $role = $this->findRole($data['role_id']);
        $unitIds = $this->authorizeGrant($actor, $role, $data['all_units'], $data['unit_ids'] ?? []);

        return DB::transaction(function () use ($data, $role, $unitIds) {
            $temporaryPassword = null;
            $user = User::findByEmail($data['email']);

            if ($user) {
                $exists = Membership::query()->where('user_id', $user->id)->exists();
                if ($exists) {
                    throw new BusinessRuleException('member_exists', 'Esta pessoa já faz parte da equipe.', 409);
                }
            } else {
                // Senha provisória gerada no servidor, exibida uma única vez ao gestor e
                // trocada obrigatoriamente no primeiro acesso.
                $temporaryPassword = Str::password(12, symbols: false);
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $temporaryPassword,
                    'must_change_password' => true,
                    'status' => User::STATUS_ACTIVE,
                ]);
            }

            $membership = Membership::create([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'all_units' => $data['all_units'],
                'status' => Membership::STATUS_ACTIVE,
            ]);
            $membership->units()->sync($unitIds);

            $this->audit->record('member.created', $membership, null, [
                'user_id' => $user->id,
                'role' => $role->key,
                'all_units' => $membership->all_units,
                'unit_ids' => $unitIds,
            ]);

            return ['membership' => $membership->load(['role', 'units', 'user']), 'temporary_password' => $temporaryPassword];
        });
    }

    /**
     * @param  array{role_id?: string, all_units?: bool, unit_ids?: list<string>, status?: string}  $data
     */
    public function update(Membership $target, array $data): Membership
    {
        $actor = $this->context->membership();

        if ($target->id === $actor->id) {
            throw new BusinessRuleException('cannot_edit_self', 'Você não pode alterar o seu próprio acesso.', 403);
        }

        if (! $target->role->isSubsetOf($actor->role)) {
            throw new BusinessRuleException('insufficient_role', 'Você não pode alterar o acesso de alguém com perfil superior ao seu.', 403);
        }

        $role = isset($data['role_id']) ? $this->findRole($data['role_id']) : $target->role;
        $allUnits = $data['all_units'] ?? $target->all_units;
        $unitIds = array_key_exists('unit_ids', $data)
            ? $data['unit_ids']
            : array_values($target->units->map(fn (Unit $u): string => $u->id)->all());
        $unitIds = $this->authorizeGrant($actor, $role, $allUnits, $unitIds);
        $status = $data['status'] ?? $target->status;

        return DB::transaction(function () use ($target, $role, $allUnits, $unitIds, $status) {
            // Trava os vínculos de proprietário para que duas alterações simultâneas
            // não removam, juntas, o último proprietário.
            $ownerRoleId = Role::query()->where('key', SystemRole::Owner->value)->value('id');
            Membership::query()->where('role_id', $ownerRoleId)->lockForUpdate()->get();

            $target = Membership::query()->with(['role', 'units'])->lockForUpdate()->findOrFail($target->id);
            $before = [
                'role' => $target->role->key,
                'all_units' => $target->all_units,
                'unit_ids' => $target->units->pluck('id')->sort()->values()->all(),
                'status' => $target->status,
            ];

            $target->role_id = $role->id;
            $target->all_units = $allUnits;
            $target->status = $status;
            $target->save();
            $target->units()->sync($unitIds);

            $this->assertActiveOwnerRemains($ownerRoleId);

            $target->load(['role', 'units', 'user']);
            $after = [
                'role' => $target->role->key,
                'all_units' => $target->all_units,
                'unit_ids' => $target->units->pluck('id')->sort()->values()->all(),
                'status' => $target->status,
            ];

            $old = array_diff_assoc(array_map('json_encode', $before), array_map('json_encode', $after));
            if ($old !== []) {
                $keys = array_keys($old);
                $this->audit->record(
                    $before['status'] !== $after['status'] ? "member.{$after['status']}" : 'member.updated',
                    $target,
                    array_intersect_key($before, array_flip($keys)),
                    array_intersect_key($after, array_flip($keys)),
                );
            }

            return $target;
        });
    }

    private function findRole(string $roleId): Role
    {
        // Consulta filtrada pela organização do contexto: papel de outra organização = não encontrado.
        $role = Role::query()->find($roleId);

        if (! $role) {
            throw new BusinessRuleException('role_not_found', 'Perfil não encontrado.');
        }

        return $role;
    }

    /**
     * @param  list<string>  $unitIds
     * @return list<string> IDs de unidade válidos (vazio quando all_units)
     */
    private function authorizeGrant(Membership $actor, Role $role, bool $allUnits, array $unitIds): array
    {
        if (! $role->isSubsetOf($actor->role)) {
            throw new BusinessRuleException('role_escalation', 'Você não pode conceder um perfil com permissões que você não tem.', 403);
        }

        if ($allUnits) {
            if (! $actor->all_units) {
                throw new BusinessRuleException('unit_escalation', 'Você não pode conceder acesso a todas as unidades.', 403);
            }

            return [];
        }

        $unitIds = array_values(array_unique($unitIds));
        if ($unitIds === []) {
            throw new BusinessRuleException('units_required', 'Selecione ao menos uma unidade.');
        }

        $units = Unit::query()->whereIn('id', $unitIds)->get();
        if ($units->count() !== count($unitIds)) {
            throw new BusinessRuleException('unit_not_found', 'Unidade não encontrada.');
        }

        foreach ($units as $unit) {
            if (! $actor->canAccessUnit($unit)) {
                throw new BusinessRuleException('unit_escalation', 'Você não pode conceder acesso a uma unidade que você não acessa.', 403);
            }
        }

        return $unitIds;
    }

    private function assertActiveOwnerRemains(?string $ownerRoleId): void
    {
        $activeOwners = Membership::query()
            ->where('role_id', $ownerRoleId)
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereHas('user', fn ($q) => $q->where('status', User::STATUS_ACTIVE))
            ->count();

        if ($activeOwners === 0) {
            throw new BusinessRuleException('last_owner', 'A organização precisa de ao menos um proprietário ativo.', 409);
        }
    }
}
