<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Nome de exibição e segunda chamada (entrega 1.12, N1–N6). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', fn (Blueprint $t) => $t->string('display_name', 20)->nullable());
        Schema::table('visits', function (Blueprint $t) {
            $t->string('display_name', 20)->nullable();
            $t->smallInteger('missed_count')->default(0);
        });
        DB::statement('ALTER TABLE visits ADD CONSTRAINT visits_missed_count_check CHECK (missed_count BETWEEN 0 AND 1)');
    }

    public function down(): void
    {
        Schema::table('visits', fn (Blueprint $t) => $t->dropColumn(['display_name', 'missed_count']));
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn('display_name'));
    }
};
