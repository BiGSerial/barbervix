<?php

use App\Domain\Ledger\ChartOfAccounts;
use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registro financeiro (1.24b, ADR-0010): plano de contas gerencial, centros de custo, contas
 * financeiras (representações de contas externas: gaveta, banco, adquirente — nada é oferecido
 * pelo software) e lançamentos somente-inserção.
 *
 * Cada lançamento separa o efeito no resultado (result_cents, por competência) do efeito no caixa
 * (cash_cents, por data de liquidação). Idempotência por event_key única. Correção por estorno
 * (reversal_of), nunca por alteração.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chart_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('key', 40)->nullable(); // contas do sistema; personalizadas não têm
            $table->string('code', 12);
            $table->string('name', 80);
            $table->string('nature', 12); // revenue, deduction, cost, expense, non_result
            $table->string('dre_group', 24)->nullable();
            $table->boolean('system')->default(false);
            $table->boolean('active')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'key']);
            $table->unique(['organization_id', 'code']);
        });
        Schema::table('chart_accounts', fn (Blueprint $table) => $table->foreign('parent_id')->references('id')->on('chart_accounts')->restrictOnDelete());
        DB::statement("ALTER TABLE chart_accounts ADD CONSTRAINT chart_accounts_check CHECK (
            nature IN ('revenue', 'deduction', 'cost', 'expense', 'non_result') AND (system = (key IS NOT NULL))
            AND ((nature = 'non_result') = (dre_group IS NULL)))");

        Schema::create('cost_centers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('code', 12);
            $table->string('name', 60);
            $table->boolean('active')->default(true);
            $table->timestampsTz();
            $table->unique(['organization_id', 'code']);
        });

        Schema::create('financial_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 16); // cash_drawer, bank, acquirer, payment_provider, other
            $table->string('name', 60);
            $table->string('institution', 60)->nullable();
            $table->string('account_hint', 20)->nullable(); // final da conta, sem número completo
            $table->bigInteger('opening_balance_cents')->default(0);
            $table->date('opening_on')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE financial_accounts ADD CONSTRAINT financial_accounts_check CHECK (
            kind IN ('cash_drawer', 'bank', 'acquirer', 'payment_provider', 'other')
            AND opening_balance_cents BETWEEN -100000000000 AND 100000000000 AND (kind <> 'cash_drawer' OR unit_id IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX financial_accounts_one_drawer ON financial_accounts (unit_id) WHERE kind = 'cash_drawer'");

        Schema::table('payment_methods', fn (Blueprint $table) => $table->foreignUuid('financial_account_id')->nullable()->constrained()->restrictOnDelete());
        Schema::table('bills', function (Blueprint $table) {
            $table->foreignUuid('chart_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('cost_center_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('counterparty_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('financial_account_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('event_key', 120);
            $table->string('nature', 24);
            $table->foreignUuid('chart_account_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('cost_center_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('counterparty_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('financial_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('result_cents')->default(0); // + aumenta o resultado, − reduz (competência)
            $table->bigInteger('cash_cents')->default(0); // + entra, − sai (liquidação)
            $table->date('occurred_on'); // data do fato, no fuso da unidade
            $table->date('competence')->nullable(); // 1º dia do mês; obrigatório quando há resultado
            $table->date('due_on')->nullable();
            $table->date('settled_on')->nullable(); // obrigatório quando há caixa
            $table->string('origin_type', 24);
            $table->uuid('origin_id')->nullable();
            $table->uuid('group_id')->nullable(); // transferências e lançamentos ligados
            $table->string('description', 160);
            $table->uuid('reversal_of')->nullable()->unique();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['organization_id', 'event_key']);
            $table->index(['unit_id', 'competence']);
            $table->index(['unit_id', 'settled_on']);
            $table->index(['origin_type', 'origin_id']);
            $table->index(['fiscal_entity_id', 'competence']);
            $table->index(['financial_account_id', 'settled_on']);
        });
        Schema::table('ledger_entries', fn (Blueprint $table) => $table->foreign('reversal_of')->references('id')->on('ledger_entries')->restrictOnDelete());
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_check CHECK (
            (result_cents <> 0 OR cash_cents <> 0)
            AND ((cash_cents <> 0) = (settled_on IS NOT NULL))
            AND (result_cents = 0 OR competence IS NOT NULL)
            AND (competence IS NULL OR EXTRACT(DAY FROM competence) = 1)
            AND abs(result_cents) <= 100000000000 AND abs(cash_cents) <= 100000000000)');
        // Somente inserção: correção por estorno. DELETE só no descarte declarado da barbearia (S4).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION ledger_entries_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND current_setting('barbervix.audit_purge_org', true) = OLD.organization_id::text THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'ledger_entries é somente inserção (%).', TG_OP;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER ledger_entries_no_update_delete BEFORE UPDATE OR DELETE ON ledger_entries FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entries_no_truncate BEFORE TRUNCATE ON ledger_entries FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable();
        SQL);

        foreach (DB::table('organizations')->pluck('id') as $orgId) {
            if (DB::table('roles')->where('organization_id', $orgId)->exists()) {
                ChartOfAccounts::seedRaw((string) $orgId);
            }
        }
        RoleGrants::grant(['owner' => ['ledger.manage'], 'manager' => ['ledger.manage']]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['ledger.manage']);
        DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_no_update_delete ON ledger_entries; DROP TRIGGER IF EXISTS ledger_entries_no_truncate ON ledger_entries;');
        Schema::dropIfExists('ledger_entries');
        DB::unprepared('DROP FUNCTION IF EXISTS ledger_entries_immutable()');
        Schema::table('bills', function (Blueprint $table) {
            foreach (['chart_account_id', 'cost_center_id', 'counterparty_id', 'financial_account_id'] as $col) {
                $table->dropConstrainedForeignId($col);
            }
        });
        Schema::table('payment_methods', fn (Blueprint $table) => $table->dropConstrainedForeignId('financial_account_id'));
        Schema::dropIfExists('financial_accounts');
        Schema::dropIfExists('cost_centers');
        Schema::dropIfExists('chart_accounts');
    }
};
