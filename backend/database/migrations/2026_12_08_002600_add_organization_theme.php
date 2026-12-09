<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 1.21: tema de fundo, tema da TV e chaves de recurso por barbearia. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('theme', 16)->default('classic');
            $table->string('tv_theme', 8)->default('dark');
            $table->jsonb('features')->nullable(); // vazio = padrões (App\Domain\Organizations\Features)
        });
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_theme_check CHECK (theme IN ('classic','graphite','navy','wood') AND tv_theme IN ('dark','light'))");
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn(['theme', 'tv_theme', 'features']));
    }
};
