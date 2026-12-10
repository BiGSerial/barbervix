<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Contas a receber (1.24, docs/etapa-1/financeiro.md F20–F28): cartão a cair, fiado e entradas
 * avulsas (com parcelas e recorrência). Registro: nada aqui recebe dinheiro (ADR-0006).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->smallInteger('settle_days')->default(0); // F20: prazo 0–60
            $table->integer('fee_bp')->default(0); // F20: taxa em centésimos de ponto percentual (0–2000)
        });
        DB::statement('ALTER TABLE payment_methods DROP CONSTRAINT payment_methods_kind_check');
        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_kind_check CHECK (kind IN ('cash', 'pix', 'debit', 'credit', 'other', 'account'))");
        DB::statement("CREATE UNIQUE INDEX payment_methods_one_account ON payment_methods (unit_id) WHERE kind = 'account'");
        DB::statement('ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_settle CHECK (settle_days BETWEEN 0 AND 60 AND fee_bp BETWEEN 0 AND 2000)');
        Schema::table('payments', fn (Blueprint $table) => $table->date('due_on')->nullable()); // fiado (F24)
        // F26: recebimento de fiado no caixa é uma linha própria ("receipt"), positiva e sem estorno
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_check');
        DB::statement(<<<'SQL'
            ALTER TABLE payments ADD CONSTRAINT payments_check CHECK (
                (kind IN ('payment', 'receipt') AND amount_cents > 0 AND reversal_of IS NULL)
                OR (kind = 'reversal' AND amount_cents < 0 AND reversal_of IS NOT NULL)
            )
        SQL);

        Schema::create('receivables', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('source', 10); // card, account (fiado), manual
            $table->string('category', 20)->nullable(); // manual: chair_rental, equipment_sale, other_income
            $table->string('status', 10); // pending, received, cancelled
            $table->string('description', 120);
            $table->bigInteger('gross_cents'); // negativo: "estorno a descontar" (F22)
            $table->bigInteger('fee_cents')->default(0);
            $table->bigInteger('net_cents');
            $table->integer('fee_bp')->default(0);
            $table->date('competence');
            $table->date('expected_on'); // previsão (cartão) ou vencimento (fiado/avulsa)
            $table->foreignUuid('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('tab_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('counterparty_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('payment_method_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('financial_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('recurring_id')->nullable()->constrained('recurring_entries')->restrictOnDelete();
            $table->uuid('group_id')->nullable(); // parcelas de uma mesma entrada
            $table->smallInteger('installment')->nullable();
            $table->smallInteger('installments')->nullable();
            $table->uuid('parent_id')->nullable(); // saldo de recebimento parcial
            $table->uuid('reversal_of')->nullable(); // estorno a descontar
            $table->date('received_on')->nullable();
            $table->bigInteger('received_cents')->nullable();
            $table->foreignUuid('received_payment_id')->nullable()->constrained('payments')->restrictOnDelete(); // fiado recebido no caixa
            $table->foreignUuid('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 200)->nullable();
            $table->string('cancel_reason', 200)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'unit_id', 'status', 'expected_on']);
            $table->index(['client_id', 'status']);
            $table->unique('payment_id');
            $table->unique(['recurring_id', 'competence']);
        });
        Schema::table('receivables', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('receivables')->restrictOnDelete();
            $table->foreign('reversal_of')->references('id')->on('receivables')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE receivables ADD CONSTRAINT receivables_check CHECK (source IN ('card','account','manual') AND status IN ('pending','received','cancelled') AND net_cents = gross_cents - fee_cents)");

        // F24: toda unidade ganha a forma Fiado, desativada
        foreach (DB::table('units')->get(['id', 'organization_id']) as $unit) {
            DB::table('payment_methods')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'organization_id' => $unit->organization_id, 'unit_id' => $unit->id, 'name' => 'Fiado', 'kind' => 'account',
                'active' => false, 'position' => 9, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('payment_methods')->where('kind', 'account')->whereNotIn('id', DB::table('payments')->select('payment_method_id'))->delete();
        Schema::dropIfExists('receivables');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_check');
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_check CHECK ((kind = 'payment' AND amount_cents > 0 AND reversal_of IS NULL) OR (kind = 'reversal' AND amount_cents < 0 AND reversal_of IS NOT NULL)) NOT VALID");
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('due_on'));
        DB::statement('ALTER TABLE payment_methods DROP CONSTRAINT IF EXISTS payment_methods_settle');
        Schema::table('payment_methods', fn (Blueprint $table) => $table->dropColumn(['settle_days', 'fee_bp']));
        DB::statement('DROP INDEX IF EXISTS payment_methods_one_account');
        DB::statement('ALTER TABLE payment_methods DROP CONSTRAINT payment_methods_kind_check');
        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_kind_check CHECK (kind IN ('cash', 'pix', 'debit', 'credit', 'other'))");
    }
};
