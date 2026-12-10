<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Perfil "Contador" (1.30) nas organizações existentes. Novas organizações recebem pelo SystemRole. */
return new class extends Migration
{
    public function up(): void
    {
        $permissions = json_encode(array_map(fn (Permission $p) => $p->value, SystemRole::Accountant->permissions()));
        foreach (DB::table('organizations')->pluck('id') as $orgId) {
            if (DB::table('roles')->where('organization_id', $orgId)->where('key', 'accountant')->exists()) {
                continue;
            }
            DB::table('roles')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $orgId, 'key' => 'accountant', 'name' => SystemRole::Accountant->label(),
                'is_system' => true, 'permissions' => $permissions, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $inUse = DB::table('memberships')->whereIn('role_id', DB::table('roles')->where('key', 'accountant')->select('id'))->exists();
        if (! $inUse) {
            DB::table('roles')->where('key', 'accountant')->where('is_system', true)->delete();
        }
    }
};
