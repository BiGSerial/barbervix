<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contas a pagar, gastos fixos e salário (1.23, docs/etapa-1/financeiro.md F9–F17).
 * Registros apenas: nada conversa com banco (ADR-0006).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('direction', 3); // out = gasto fixo, in = entrada recorrente (1.24)
            $table->string('category', 24);
            $table->string('description', 80);
            $table->bigInteger('amount_cents');
            $table->smallInteger('due_day');
            $table->date('starts_on'); // primeiro dia do mês
            $table->date('ends_on')->nullable(); // primeiro dia do último mês
            $table->foreignUuid('membership_id')->nullable()->constrained()->restrictOnDelete(); // salário (F15)
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['unit_id', 'active']);
        });
        DB::statement("ALTER TABLE recurring_entries ADD CONSTRAINT recurring_entries_check CHECK (
            direction IN ('out', 'in') AND amount_cents BETWEEN 1 AND 100000000 AND due_day BETWEEN 1 AND 28
            AND EXTRACT(DAY FROM starts_on) = 1 AND (ends_on IS NULL OR (EXTRACT(DAY FROM ends_on) = 1 AND ends_on >= starts_on))
            AND (membership_id IS NULL OR (direction = 'out' AND category = 'staff')))");

        Schema::create('bills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('category', 24);
            $table->string('description', 80);
            $table->bigInteger('amount_cents');
            $table->date('competence'); // primeiro dia do mês (F4)
            $table->date('due_on');
            $table->string('note', 200)->nullable();
            $table->string('status', 10)->default('open');
            $table->foreignUuid('recurring_id')->nullable()->constrained('recurring_entries')->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('paid_on')->nullable();
            $table->bigInteger('paid_cents')->nullable();
            $table->bigInteger('deductions_cents')->default(0);
            $table->string('paid_method', 16)->nullable();
            $table->string('paid_note', 200)->nullable();
            $table->foreignUuid('cash_movement_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 200)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['recurring_id', 'competence']); // F10: uma conta por gasto fixo e mês
            $table->index(['unit_id', 'status', 'due_on']);
            $table->index(['unit_id', 'competence']);
        });
        DB::statement("ALTER TABLE bills ADD CONSTRAINT bills_check CHECK (
            amount_cents BETWEEN 1 AND 100000000 AND EXTRACT(DAY FROM competence) = 1
            AND status IN ('open', 'paid', 'cancelled')
            AND ((status = 'paid') = (paid_on IS NOT NULL AND paid_cents IS NOT NULL AND paid_method IS NOT NULL))
            AND (paid_cents IS NULL OR paid_cents BETWEEN 0 AND 100000000)
            AND deductions_cents >= 0 AND (deductions_cents = 0 OR membership_id IS NOT NULL)
            AND (paid_method IS NULL OR paid_method IN ('cash_drawer', 'pix', 'boleto', 'transfer', 'auto_debit', 'company_card'))
            AND ((status = 'cancelled') = (cancelled_at IS NOT NULL))
            AND (membership_id IS NULL OR category = 'staff'))");

        // Vales e consumo descontados no salário (F16): acertados por um recibo OU por um salário, nunca pelos dois.
        foreach (['professional_adjustments', 'professional_consumptions'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->foreignUuid('bill_id')->nullable()->constrained('bills')->restrictOnDelete());
            DB::statement("ALTER TABLE {$t} DROP CONSTRAINT {$t}_check");
            DB::statement("ALTER TABLE {$t} ADD CONSTRAINT {$t}_check CHECK (".self::checks($t, true).')');
        }
    }

    private static function checks(string $table, bool $withBill): string
    {
        $base = $table === 'professional_adjustments'
            ? "kind IN ('advance', 'bonus') AND amount_cents BETWEEN 1 AND 10000000 AND (kind = 'advance') = (method IS NOT NULL)
               AND (method IS NULL OR method IN ('cash', 'pix', 'transfer', 'other'))"
            : 'quantity BETWEEN 1 AND 10 AND unit_price_cents >= 0 AND total_cents = unit_price_cents * quantity';
        $settled = $withBill
            ? "(status = 'settled') = (payout_id IS NOT NULL OR bill_id IS NOT NULL) AND NOT (payout_id IS NOT NULL AND bill_id IS NOT NULL)"
            : "(status = 'settled') = (payout_id IS NOT NULL)";

        return "{$base} AND status IN ('open', 'settled', 'cancelled') AND {$settled}";
    }

    public function down(): void
    {
        foreach (['professional_adjustments', 'professional_consumptions'] as $t) {
            DB::table($t)->whereNotNull('bill_id')->update(['bill_id' => null, 'status' => 'open']);
            DB::statement("ALTER TABLE {$t} DROP CONSTRAINT {$t}_check");
            DB::statement("ALTER TABLE {$t} ADD CONSTRAINT {$t}_check CHECK (".self::checks($t, false).')');
            Schema::table($t, fn (Blueprint $table) => $table->dropConstrainedForeignId('bill_id'));
        }
        Schema::dropIfExists('bills');
        Schema::dropIfExists('recurring_entries');
    }
};
