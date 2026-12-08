<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Encerrar a fila (1.18, F1–F5): da unidade (professional_id nulo) ou de um barbeiro, só no dia.
        Schema::create('queue_closures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->timestampTz('closed_at');
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reopened_at')->nullable();
            $table->foreignUuid('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['unit_id', 'business_date']);
        });

        // Um encerramento em vigor por unidade/barbeiro/dia.
        DB::statement("CREATE UNIQUE INDEX queue_closures_one_open ON queue_closures
            (unit_id, COALESCE(professional_id, '00000000-0000-0000-0000-000000000000'::uuid), business_date)
            WHERE reopened_at IS NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_closures');
    }
};
