<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 1.36, S3: o perfil padrão "Profissional" deixa de listar os colegas (cadastro, folgas e bloqueios).
 * Ele vê o que é dele em "Meu dia", "Meu perfil", "Meus horários" e "Meus ganhos".
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->apply(SystemRole::Professional->permissions());
    }

    public function down(): void
    {
        $this->apply([...SystemRole::Professional->permissions(), Permission::ProfessionalsView]);
    }

    /** @param  list<Permission>  $permissions */
    private function apply(array $permissions): void
    {
        DB::table('roles')->where('key', 'professional')->where('is_system', true)
            ->update(['permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $permissions)), 'updated_at' => now()]);
    }
};
