<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encerramento mensal (1.29) por empresa (CNPJ) e competência. Estados: aberto, em conferência,
 * encerrado, disponibilizado, validado pelo contador. Cada encerramento grava uma versão imutável
 * (fotografia + SHA-256); reabertura só pelo proprietário, com motivo; nenhuma versão é apagada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('period_closings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->nullable()->constrained()->restrictOnDelete(); // null = unidades sem CNPJ
            $table->date('competence');
            $table->string('status', 12)->default('open'); // open, review, closed, delivered, validated
            $table->integer('version')->default(0);
            $table->uuid('current_version_id')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE period_closings ADD CONSTRAINT period_closings_status CHECK (status IN ('open','review','closed','delivered','validated'))");
        DB::statement('ALTER TABLE period_closings ADD CONSTRAINT period_closings_month CHECK (extract(day from competence) = 1)');
        DB::statement("CREATE UNIQUE INDEX period_closings_scope ON period_closings (organization_id, COALESCE(fiscal_entity_id, '00000000-0000-0000-0000-000000000000'::uuid), competence)");

        Schema::create('period_closing_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('closing_id')->constrained('period_closings')->restrictOnDelete();
            $table->integer('version');
            $table->jsonb('snapshot');
            $table->char('sha256', 64);
            $table->string('note', 300)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['closing_id', 'version']);
        });
        // versão encerrada é imutável (como o registro financeiro)
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION period_closing_versions_immutable() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'period_closing_versions é somente inclusão';
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER period_closing_versions_no_change BEFORE UPDATE OR DELETE ON period_closing_versions
                FOR EACH ROW EXECUTE FUNCTION period_closing_versions_immutable();
        SQL);

        Schema::create('period_closing_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('closing_id')->constrained('period_closings')->restrictOnDelete();
            $table->string('action', 16); // review, back_to_open, close, deliver, validate, return, reopen
            $table->string('from_status', 12);
            $table->string('to_status', 12);
            $table->integer('version');
            $table->string('note', 300)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->index(['closing_id', 'created_at']);
        });

        RoleGrants::grant([
            'owner' => ['accounting.view', 'accounting.export', 'accounting.close', 'accounting.reopen'],
            'manager' => ['accounting.view', 'accounting.export', 'accounting.close'],
        ]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['accounting.view', 'accounting.export', 'accounting.close', 'accounting.reopen', 'accounting.review']);
        Schema::dropIfExists('period_closing_events');
        DB::unprepared('DROP TRIGGER IF EXISTS period_closing_versions_no_change ON period_closing_versions; DROP FUNCTION IF EXISTS period_closing_versions_immutable();');
        Schema::dropIfExists('period_closing_versions');
        Schema::dropIfExists('period_closings');
    }
};
