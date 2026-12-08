<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Consumo do profissional, descontado no acerto (entrega 1.15). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('professional_consumptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained()->restrictOnDelete();
            $table->string('product_name', 80);
            $table->smallInteger('quantity');
            $table->bigInteger('unit_price_cents'); // o cobrado: preço da equipe ou o normal
            $table->bigInteger('regular_price_cents'); // preço de venda normal no momento (relatório)
            $table->bigInteger('unit_cost_cents')->nullable(); // custo do produto no momento (relatório)
            $table->bigInteger('total_cents');
            $table->timestampTz('consumed_at');
            $table->date('business_date');
            $table->string('status', 10)->default('open');
            $table->foreignUuid('payout_id')->nullable()->constrained('commission_payouts')->restrictOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestampsTz();
            $table->index(['professional_id', 'unit_id', 'status', 'business_date']);
            $table->index(['unit_id', 'business_date']);
        });
        DB::statement("ALTER TABLE professional_consumptions ADD CONSTRAINT professional_consumptions_check CHECK (
            quantity BETWEEN 1 AND 10 AND unit_price_cents >= 0 AND total_cents = unit_price_cents * quantity
            AND status IN ('open', 'settled', 'cancelled') AND ((status = 'settled') = (payout_id IS NOT NULL)))");

        // Vales/adiantamentos e bônus registrados na data em que acontecem (1.15, K17–K21).
        Schema::create('professional_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10);
            $table->bigInteger('amount_cents');
            $table->string('method', 10)->nullable();
            $table->string('description', 120);
            $table->date('occurred_on');
            $table->string('status', 10)->default('open');
            $table->foreignUuid('payout_id')->nullable()->constrained('commission_payouts')->restrictOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 200)->nullable();
            $table->timestampsTz();
            $table->index(['professional_id', 'unit_id', 'status', 'occurred_on']);
        });
        DB::statement("ALTER TABLE professional_adjustments ADD CONSTRAINT professional_adjustments_check CHECK (
            kind IN ('advance', 'bonus') AND amount_cents BETWEEN 1 AND 10000000
            AND ((kind = 'advance') = (method IS NOT NULL)) AND (method IS NULL OR method IN ('cash', 'pix', 'transfer', 'other'))
            AND status IN ('open', 'settled', 'cancelled') AND ((status = 'settled') = (payout_id IS NOT NULL)))");

        Schema::table('products', fn (Blueprint $t) => $t->bigInteger('staff_price_cents')->nullable()); // preço para a equipe (vazio = normal)
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_staff_price_check CHECK (staff_price_cents IS NULL OR staff_price_cents BETWEEN 0 AND 1000000)');
        Schema::table('commission_payouts', fn (Blueprint $t) => $t->bigInteger('consumption_cents')->default(0));
        DB::statement('ALTER TABLE commission_payouts ADD CONSTRAINT commission_payouts_consumption_check CHECK (consumption_cents >= 0)');

        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_check');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_check CHECK (
            kind IN ('entry', 'count', 'loss', 'sale', 'sale_return', 'staff_use', 'staff_return') AND quantity <> 0 AND balance_after BETWEEN 0 AND 99999
            AND (unit_cost_cents IS NULL OR unit_cost_cents BETWEEN 0 AND 1000000)
            AND ((kind IN ('entry', 'sale_return', 'staff_return') AND quantity > 0) OR (kind IN ('loss', 'sale', 'staff_use') AND quantity < 0) OR kind = 'count'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_check');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_check CHECK (
            kind IN ('entry', 'count', 'loss', 'sale', 'sale_return') AND quantity <> 0 AND balance_after BETWEEN 0 AND 99999
            AND (unit_cost_cents IS NULL OR unit_cost_cents BETWEEN 0 AND 1000000)
            AND ((kind IN ('entry', 'sale_return') AND quantity > 0) OR (kind IN ('loss', 'sale') AND quantity < 0) OR kind = 'count'))");
        Schema::table('commission_payouts', fn (Blueprint $t) => $t->dropColumn('consumption_cents'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('staff_price_cents'));
        Schema::dropIfExists('professional_adjustments');
        Schema::dropIfExists('professional_consumptions');
    }
};
