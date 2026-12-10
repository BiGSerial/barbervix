<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comprovantes e documentos privados (1.27): arquivo em disco privado, hash SHA-256, vínculo a um
 * registro (conta, recebível, lançamento, contraparte, vínculo), retenção definida e descarte com motivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 16); // receipt, invoice, contract, statement, other
            $table->string('attachable_type', 24)->nullable(); // bill, receivable, ledger_entry, counterparty, contract
            $table->uuid('attachable_id')->nullable();
            $table->date('competence')->nullable(); // 1º dia do mês
            $table->string('title', 120);
            $table->string('extension', 8);
            $table->string('mime', 80);
            $table->bigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('path', 200);
            $table->date('retention_until');
            $table->foreignUuid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('discarded_at')->nullable();
            $table->foreignUuid('discarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('discard_reason', 200)->nullable();
            $table->timestampTz('purged_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'attachable_type', 'attachable_id']);
            $table->index(['organization_id', 'competence']);
        });
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_kind CHECK (kind IN ('receipt','invoice','contract','statement','other'))");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_attachable CHECK ((attachable_type IS NULL) = (attachable_id IS NULL) AND (attachable_type IS NULL OR attachable_type IN ('bill','receivable','ledger_entry','counterparty','contract')))");
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_size CHECK (size_bytes > 0)');
        // o mesmo arquivo não é anexado duas vezes ao mesmo registro (deduplicação por hash)
        DB::statement('CREATE UNIQUE INDEX documents_same_file ON documents (organization_id, sha256, COALESCE(attachable_type, \'\'), COALESCE(attachable_id, \'00000000-0000-0000-0000-000000000000\'::uuid)) WHERE discarded_at IS NULL');

        RoleGrants::grant(['owner' => ['documents.view', 'documents.manage'], 'manager' => ['documents.view', 'documents.manage']]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['documents.view', 'documents.manage']);
        Schema::dropIfExists('documents');
    }
};
