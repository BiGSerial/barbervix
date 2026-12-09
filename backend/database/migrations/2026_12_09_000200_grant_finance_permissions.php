<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Financeiro (F2): proprietário e gerente dos perfis do sistema já existentes recebem finance.view/manage. */
return new class extends Migration
{
    private const NEW = ['finance.view', 'finance.manage'];

    public function up(): void
    {
        foreach (DB::table('roles')->where('is_system', true)->whereIn('key', ['owner', 'manager'])->get(['id', 'permissions']) as $role) {
            $current = json_decode((string) $role->permissions, true) ?: [];
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values(array_unique([...$current, ...self::NEW])))]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('roles')->where('is_system', true)->get(['id', 'permissions']) as $role) {
            $current = json_decode((string) $role->permissions, true) ?: [];
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values(array_diff($current, self::NEW)))]);
        }
    }
};
