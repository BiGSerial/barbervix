<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            // Nome exibido ao cliente, na equipe e no painel (o nome legal fica em `name`).
            $table->string('display_name', 60)->nullable();
            $table->char('brand_color', 7)->default('#8B1E2D');
            // Caminho no disco privado; nunca é exposto diretamente.
            $table->string('logo_path')->nullable();
            $table->timestampTz('logo_updated_at')->nullable();
        });

        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_brand_color_hex CHECK (brand_color ~ '^#[0-9A-F]{6}$')");

        Schema::table('users', function (Blueprint $table) {
            // Preferências de exibição da própria pessoa (tema, texto, densidade, tela inicial).
            $table->jsonb('preferences')->default('{}');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('preferences'));
        DB::statement('ALTER TABLE organizations DROP CONSTRAINT IF EXISTS organizations_brand_color_hex');
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn([
            'display_name', 'brand_color', 'logo_path', 'logo_updated_at',
        ]));
    }
};
