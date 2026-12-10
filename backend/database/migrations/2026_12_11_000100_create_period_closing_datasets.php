<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dados congelados de cada versão do encerramento (auditoria do 1.31): tudo o que o pacote do
 * contador mostra é gravado no ato de encerrar, cifrado, com SHA-256 que entra na fotografia da
 * versão. O pacote passa a sair só daqui, nunca de consultas aos dados atuais.
 * Somente inclusão; apagar só no descarte declarado da barbearia (S4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('period_closing_datasets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('closing_version_id')->unique()->constrained('period_closing_versions')->restrictOnDelete();
            $table->string('schema', 40);
            $table->text('data'); // JSON canônico cifrado (contém nomes e documentos de contrapartes)
            $table->char('sha256', 64); // do JSON canônico em claro
            $table->timestampTz('created_at');
        });
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION period_closing_datasets_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND current_setting('barbervix.audit_purge_org', true) = OLD.organization_id::text THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'period_closing_datasets é somente inclusão';
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER period_closing_datasets_immutable BEFORE UPDATE OR DELETE ON period_closing_datasets
                FOR EACH ROW EXECUTE FUNCTION period_closing_datasets_immutable();
        SQL);

        Schema::table('accounting_exports', function (Blueprint $table) {
            // documentos (CNPJ/CPF) das contrapartes no pacote: só com autorização expressa, auditada
            $table->boolean('include_counterparty_documents')->default(false);
        });
        RoleGrants::grant(['owner' => ['accounting.export_documents']]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['accounting.export_documents']);
        Schema::table('accounting_exports', fn (Blueprint $table) => $table->dropColumn('include_counterparty_documents'));
        Schema::dropIfExists('period_closing_datasets');
        DB::unprepared('DROP FUNCTION IF EXISTS period_closing_datasets_immutable()');
    }
};
