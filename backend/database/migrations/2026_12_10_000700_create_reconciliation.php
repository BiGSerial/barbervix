<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conciliação (1.28): extrato importado (OFX/CSV/XLSX) é evidência externa; a conferência liga linhas
 * do extrato a lançamentos do registro financeiro. Nada aqui movimenta dinheiro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statement_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('financial_account_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('document_id')->nullable()->constrained()->nullOnDelete();
            $table->string('format', 8); // ofx, csv, xlsx
            $table->string('status', 12)->default('preview'); // preview, confirmed, cancelled
            $table->date('period_from');
            $table->date('period_to');
            $table->string('account_ref', 12)->nullable(); // só os últimos dígitos informados no arquivo
            $table->boolean('account_mismatch')->default(false);
            $table->integer('lines_count');
            $table->integer('duplicates_count');
            $table->bigInteger('credits_cents');
            $table->bigInteger('debits_cents');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'financial_account_id', 'created_at']);
        });
        DB::statement("ALTER TABLE statement_imports ADD CONSTRAINT statement_imports_status CHECK (status IN ('preview','confirmed','cancelled'))");

        Schema::create('reconciliation_matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('financial_account_id')->constrained()->restrictOnDelete();
            $table->bigInteger('lines_cents');
            $table->bigInteger('entries_cents');
            $table->uuid('adjustment_group_id')->nullable(); // lançamento de tarifa/diferença criado na conferência
            $table->string('note', 200)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->timestampTz('undone_at')->nullable();
            $table->foreignUuid('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('undo_reason', 200)->nullable();
        });

        Schema::create('statement_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('import_id')->constrained('statement_imports')->cascadeOnDelete();
            $table->foreignUuid('financial_account_id')->constrained()->restrictOnDelete();
            $table->date('posted_on');
            $table->bigInteger('amount_cents'); // + entrou na conta, − saiu
            $table->string('description', 200);
            $table->string('reference', 80)->nullable(); // FITID ou documento do banco
            $table->char('dedupe_key', 64);
            $table->boolean('duplicate')->default(false);
            $table->string('status', 10); // staged, pending, matched, ignored
            $table->string('ignore_reason', 200)->nullable();
            $table->foreignUuid('match_id')->nullable()->constrained('reconciliation_matches')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'financial_account_id', 'posted_on']);
        });
        DB::statement("ALTER TABLE statement_lines ADD CONSTRAINT statement_lines_status CHECK (status IN ('staged','pending','matched','ignored'))");
        DB::statement('ALTER TABLE statement_lines ADD CONSTRAINT statement_lines_amount CHECK (amount_cents <> 0)');
        DB::statement("ALTER TABLE statement_lines ADD CONSTRAINT statement_lines_matched CHECK ((status = 'matched') = (match_id IS NOT NULL))");
        // a mesma transação do banco não entra duas vezes na mesma conta
        DB::statement("CREATE UNIQUE INDEX statement_lines_dedupe ON statement_lines (organization_id, financial_account_id, dedupe_key) WHERE status <> 'staged'");

        Schema::create('reconciliation_match_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('match_id')->constrained('reconciliation_matches')->cascadeOnDelete();
            $table->foreignUuid('ledger_entry_id')->constrained()->restrictOnDelete();
            $table->boolean('active')->default(true);
        });
        // um lançamento só está conferido com uma conferência ativa por vez
        DB::statement('CREATE UNIQUE INDEX reconciliation_entry_once ON reconciliation_match_entries (ledger_entry_id) WHERE active');

        RoleGrants::grant(['owner' => ['reconciliation.manage'], 'manager' => ['reconciliation.manage']]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['reconciliation.manage']);
        Schema::dropIfExists('reconciliation_match_entries');
        Schema::dropIfExists('statement_lines');
        Schema::dropIfExists('reconciliation_matches');
        Schema::dropIfExists('statement_imports');
    }
};
