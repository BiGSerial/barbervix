<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.39: exclusão definitiva de uma barbearia pelo Painel BarberVix (agendada, com prazo para
 * cancelar). Depois da exclusão, o registro fica só como marca (nome, situação, data) para manter
 * as cobranças da BarberVix e a auditoria; db_status vai a "closed" (ADR-0008).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->timestampTz('deletion_scheduled_for')->nullable();
            $table->uuid('deletion_requested_by')->nullable();
            $table->timestampTz('closed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn(['deletion_scheduled_for', 'deletion_requested_by', 'closed_at']));
    }
};
