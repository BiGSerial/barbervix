<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pacote do contador (1.31): ZIP gerado por job a partir da versão encerrada, com validade. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('closing_id')->constrained('period_closings')->restrictOnDelete();
            $table->foreignUuid('closing_version_id')->constrained('period_closing_versions')->restrictOnDelete();
            $table->integer('version');
            $table->string('status', 10)->default('queued'); // queued, running, ready, failed, expired
            $table->string('path', 200)->nullable();
            $table->bigInteger('size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->jsonb('manifest')->nullable();
            $table->string('error', 120)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();
            $table->index(['organization_id', 'closing_id', 'created_at']);
        });
        DB::statement("ALTER TABLE accounting_exports ADD CONSTRAINT accounting_exports_status CHECK (status IN ('queued','running','ready','failed','expired'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_exports');
    }
};
