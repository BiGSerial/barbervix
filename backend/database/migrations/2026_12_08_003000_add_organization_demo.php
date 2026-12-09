<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** S4: barbearia de demonstração (só no cadastro; nunca ligada depois) e quando foi restaurada. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('demo')->default(false);
            $table->timestampTz('demo_restored_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn(['demo', 'demo_restored_at']));
    }
};
