<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cadeira do dia do profissional (entrega 1.13, D1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('professional_day_stations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->date('day');
            $table->foreignUuid('station_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['professional_id', 'unit_id', 'day']);
            $table->index(['unit_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('professional_day_stations');
    }
};
