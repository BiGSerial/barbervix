<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->string('panel_name_format', 16)->default('first_initial');
        });
        DB::statement("ALTER TABLE units ADD CONSTRAINT units_panel_name_format_check CHECK (panel_name_format IN ('first_initial', 'first', 'initials'))");

        Schema::create('displays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('name', 40);
            $table->jsonb('sectors')->nullable();
            $table->boolean('show_professional')->default(true);
            $table->boolean('sound')->default(true);
            $table->smallInteger('highlight_sec')->default(20);
            $table->smallInteger('history_count')->default(6);
            // Só hashes: o token e o código nunca ficam em claro no banco.
            $table->char('token_hash', 64)->nullable()->unique();
            $table->char('pairing_code_hash', 64)->nullable()->unique();
            $table->timestampTz('pairing_expires_at')->nullable();
            $table->timestampTz('paired_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->string('status', 16)->default('active');
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE displays ADD CONSTRAINT displays_check CHECK (highlight_sec BETWEEN 5 AND 120 AND history_count BETWEEN 0 AND 10)');

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('displays');
        DB::statement('ALTER TABLE units DROP CONSTRAINT IF EXISTS units_panel_name_format_check');
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn('panel_name_format'));
    }
};
