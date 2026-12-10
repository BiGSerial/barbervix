<?php

namespace App\Support\Access;

use Illuminate\Support\Facades\DB;

/**
 * Concede ou retira permissões novas dos perfis do sistema já existentes, nas migrações de cada
 * entrega. Perfis criados depois recebem a lista de App\Domain\Access\SystemRole.
 */
final class RoleGrants
{
    /** @param  array<string, list<string>>  $byRoleKey */
    public static function grant(array $byRoleKey): void
    {
        foreach (DB::table('roles')->where('is_system', true)->whereIn('key', array_keys($byRoleKey))->get(['id', 'key', 'permissions']) as $role) {
            $current = json_decode((string) $role->permissions, true) ?: [];
            DB::table('roles')->where('id', $role->id)->update([
                'permissions' => json_encode(array_values(array_unique([...$current, ...$byRoleKey[$role->key]]))),
            ]);
        }
    }

    /** @param  list<string>  $permissions */
    public static function revoke(array $permissions): void
    {
        foreach (DB::table('roles')->where('is_system', true)->get(['id', 'permissions']) as $role) {
            $current = json_decode((string) $role->permissions, true) ?: [];
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values(array_diff($current, $permissions)))]);
        }
    }
}
