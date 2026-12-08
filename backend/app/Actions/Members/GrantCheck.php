<?php

namespace App\Actions\Members;

use App\Exceptions\BusinessRuleException;
use App\Models\Membership;
use App\Models\Role;
use App\Models\Unit;

/**
 * Travas de concessão de acesso, usadas ao convidar e ao alterar o acesso:
 * ninguém concede perfil ou unidade que não tem.
 */
final class GrantCheck
{
    public function findRole(string $roleId): Role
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
    public function authorize(Membership $actor, Role $role, bool $allUnits, array $unitIds): array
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
}
