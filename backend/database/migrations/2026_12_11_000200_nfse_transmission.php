<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NFS-e Nacional, 1.32b–d: certificado, assinatura, transmissão, consulta, recuperação, eventos
 * (cancelamento), substituição, distribuição por NSU, XML autorizado e DANFSe.
 * Operações reais ficam desligadas por configuração até a homologação (NFSE_TRANSMISSION_ENABLED).
 */
return new class extends Migration
{
    private const STATUSES = "'prepared','discarded','queued','submitting','unknown','authorized','rejected','cancel_pending','cancelled','replaced'";

    public function up(): void
    {
        Schema::create('fiscal_certificates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->constrained()->restrictOnDelete();
            $table->string('mode', 12)->default('own'); // own (do próprio CNPJ) ou delegated (procuração eletrônica)
            $table->text('pkcs12');   // PFX cifrado com chave própria (FISCAL_CERT_KEY), nunca a APP_KEY
            $table->text('password'); // cifrada com a mesma chave
            $table->string('holder_name', 200);
            $table->string('holder_document', 14); // CNPJ/CPF do titular (OID ICP-Brasil)
            $table->string('holder_type', 4);      // cnpj | cpf
            $table->string('serial', 80);
            $table->string('issuer', 300);
            $table->char('fingerprint_sha256', 64);
            $table->timestampTz('valid_from');
            $table->timestampTz('valid_to');
            $table->string('status', 10)->default('active'); // active, replaced, revoked
            $table->string('revoked_reason', 200)->nullable();
            $table->foreignUuid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['fiscal_entity_id', 'status']);
        });
        DB::statement("ALTER TABLE fiscal_certificates ADD CONSTRAINT fiscal_certificates_status CHECK (status IN ('active','replaced','revoked'))");
        DB::statement("ALTER TABLE fiscal_certificates ADD CONSTRAINT fiscal_certificates_mode CHECK (mode IN ('own','delegated'))");
        DB::statement("CREATE UNIQUE INDEX fiscal_certificates_one_active ON fiscal_certificates (fiscal_entity_id) WHERE status = 'active'");

        Schema::table('nfse_profiles', function (Blueprint $table) {
            // IBS/CBS (grupo IBSCBS da DPS 1.02): só com os códigos definidos pelo contador; nada presumido
            $table->char('ibscbs_cst', 3)->nullable();
            $table->char('ibscbs_class_trib', 6)->nullable();
            $table->char('ibscbs_ind_final', 1)->nullable();
            $table->char('ibscbs_ind_op', 6)->nullable();
        });

        DB::statement('ALTER TABLE nfse_documents ALTER COLUMN status TYPE varchar(16)'); // cancel_pending
        Schema::table('nfse_documents', function (Blueprint $table) {
            $table->text('signed_xml')->nullable();      // DPS assinada (bytes exatos transmitidos), cifrada
            $table->char('signed_sha256', 64)->nullable();
            $table->text('authorized_xml')->nullable();  // NFS-e autorizada devolvida pelo governo, cifrada
            $table->char('authorized_sha256', 64)->nullable();
            $table->string('access_key', 50)->nullable()->unique(); // chave de acesso (gerada pelo governo)
            $table->string('nfse_number', 13)->nullable();
            $table->timestampTz('authorized_at')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error_code', 40)->nullable();
            $table->string('last_error_message', 300)->nullable(); // descrição do governo, sem dados pessoais
            $table->foreignUuid('replaces_document_id')->nullable()->constrained('nfse_documents')->restrictOnDelete();
            $table->char('replace_reason_code', 2)->nullable();
            $table->string('replace_reason', 255)->nullable();
            $table->char('cancel_reason_code', 1)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('certificate_id')->nullable()->constrained('fiscal_certificates')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE nfse_documents DROP CONSTRAINT nfse_documents_status');
        DB::statement('ALTER TABLE nfse_documents ADD CONSTRAINT nfse_documents_status CHECK (status IN ('.self::STATUSES.'))');
        DB::statement('DROP INDEX nfse_documents_active_tab');
        // uma nota viva por comanda; a substituta convive com a original até ser autorizada (aí a original vira "replaced")
        DB::statement("CREATE UNIQUE INDEX nfse_documents_active_tab ON nfse_documents (tab_id) WHERE replaces_document_id IS NULL AND status IN ('prepared','queued','submitting','unknown','authorized','cancel_pending')");
        DB::statement("CREATE UNIQUE INDEX nfse_documents_active_replacement ON nfse_documents (replaces_document_id) WHERE status IN ('prepared','queued','submitting','unknown','authorized','cancel_pending')");

        Schema::create('nfse_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained('nfse_documents')->restrictOnDelete();
            $table->char('type', 6);     // 101101 cancelamento (XSD tiposEventos 1.02)
            $table->string('request_id', 59)->unique(); // Id do pedRegEvento: PRE + chave + tipo
            $table->string('status', 10); // pending, registered, rejected, unknown
            $table->text('request_xml');  // pedido assinado, cifrado
            $table->text('event_xml')->nullable(); // evento devolvido, cifrado
            $table->string('error_code', 40)->nullable();
            $table->string('error_message', 300)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE nfse_events ADD CONSTRAINT nfse_events_status CHECK (status IN ('pending','registered','rejected','unknown'))");

        // trilha técnica: só metadados (sem XML, sem documento de pessoa)
        Schema::create('nfse_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->nullable()->constrained('nfse_documents')->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->constrained()->restrictOnDelete();
            $table->string('operation', 20); // submit, find_dps, get_nfse, event, distribution, parameters
            $table->string('environment', 12);
            $table->smallInteger('http_status')->nullable();
            $table->string('outcome', 20);   // ok, rejected, not_found, timeout, error, unreadable
            $table->string('codes', 200)->nullable();
            $table->integer('duration_ms');
            $table->timestampTz('created_at');
            $table->index(['fiscal_entity_id', 'created_at']);
        });

        Schema::create('nfse_distribution_cursors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->constrained()->restrictOnDelete();
            $table->string('environment', 12);
            $table->bigInteger('last_nsu')->default(0);
            $table->timestampTz('synced_at')->nullable();
            $table->string('last_error_code', 40)->nullable();
            $table->timestampsTz();
            $table->unique(['fiscal_entity_id', 'environment']);
        });

        Schema::create('nfse_received_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->constrained()->restrictOnDelete();
            $table->string('environment', 12);
            $table->bigInteger('nsu');
            $table->string('access_key', 50)->nullable();
            $table->string('document_type', 30);  // NFSE, EVENTO, DPS... (TipoDocumento do ADN)
            $table->string('event_type', 60)->nullable();
            $table->text('xml');                   // cifrado
            $table->char('xml_sha256', 64);
            $table->timestampTz('generated_at')->nullable();
            $table->foreignUuid('document_id')->nullable()->constrained('nfse_documents')->nullOnDelete(); // nota própria correspondente
            $table->timestampTz('created_at');
            $table->unique(['fiscal_entity_id', 'environment', 'nsu']);
            $table->index('access_key');
        });

        RoleGrants::grant(['owner' => ['nfse.transmit'], 'manager' => ['nfse.transmit']]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['nfse.transmit']);
        Schema::dropIfExists('nfse_received_documents');
        Schema::dropIfExists('nfse_distribution_cursors');
        Schema::dropIfExists('nfse_attempts');
        Schema::dropIfExists('nfse_events');
        DB::statement('DROP INDEX IF EXISTS nfse_documents_active_tab');
        DB::statement('DROP INDEX IF EXISTS nfse_documents_active_replacement');
        DB::statement("DELETE FROM nfse_documents WHERE status NOT IN ('prepared','discarded')");
        DB::statement('ALTER TABLE nfse_documents DROP CONSTRAINT nfse_documents_status');
        DB::statement("ALTER TABLE nfse_documents ADD CONSTRAINT nfse_documents_status CHECK (status IN ('prepared','discarded'))");
        DB::statement("CREATE UNIQUE INDEX nfse_documents_active_tab ON nfse_documents (tab_id) WHERE status <> 'discarded'");
        DB::statement('ALTER TABLE nfse_documents ALTER COLUMN status TYPE varchar(12)');
        Schema::table('nfse_documents', fn (Blueprint $t) => $t->dropConstrainedForeignId('certificate_id'));
        Schema::table('nfse_documents', fn (Blueprint $t) => $t->dropConstrainedForeignId('replaces_document_id'));
        Schema::table('nfse_documents', fn (Blueprint $t) => $t->dropColumn(['signed_xml', 'signed_sha256', 'authorized_xml', 'authorized_sha256', 'access_key', 'nfse_number',
            'authorized_at', 'submitted_at', 'attempts', 'last_error_code', 'last_error_message', 'replace_reason_code', 'replace_reason', 'cancel_reason_code', 'cancel_reason', 'cancelled_at']));
        Schema::table('nfse_profiles', fn (Blueprint $t) => $t->dropColumn(['ibscbs_cst', 'ibscbs_class_trib', 'ibscbs_ind_final', 'ibscbs_ind_op']));
        Schema::dropIfExists('fiscal_certificates');
    }
};
