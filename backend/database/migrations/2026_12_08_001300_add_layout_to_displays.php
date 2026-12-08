<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Modelo da tela do painel (entrega 1.11, T9). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('displays', function (Blueprint $table) {
            $table->string('layout', 15)->default('professionals');
        });
        DB::statement("ALTER TABLE displays ADD CONSTRAINT displays_layout_check CHECK (layout IN ('professionals', 'calls'))");
    }

    public function down(): void
    {
        Schema::table('displays', fn (Blueprint $table) => $table->dropColumn('layout'));
    }
};
