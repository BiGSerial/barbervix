<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Meta de espera do cliente por unidade (1.26): base do "dentro da meta". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', fn (Blueprint $table) => $table->smallInteger('wait_target_minutes')->default(15));
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_wait_target CHECK (wait_target_minutes BETWEEN 1 AND 240)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE units DROP CONSTRAINT IF EXISTS units_wait_target');
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn('wait_target_minutes'));
    }
};
