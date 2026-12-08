<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Ficha técnica do serviço (kit de insumos), produto insumo e custo congelado na comanda (entrega 1.16). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('usage', 10)->default('sale');
        });
        DB::statement('ALTER TABLE products ALTER COLUMN price_cents DROP NOT NULL');
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_check');
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_check CHECK (
            usage IN ('sale', 'supply', 'both')
            AND ((usage = 'supply' AND price_cents IS NULL AND cost_cents IS NOT NULL) OR (usage <> 'supply' AND price_cents BETWEEN 1 AND 1000000))
            AND (cost_cents IS NULL OR cost_cents BETWEEN 0 AND 1000000) AND status IN ('active', 'inactive'))");

        Schema::create('service_supplies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('service_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained()->restrictOnDelete();
            $table->string('mode', 10);
            $table->integer('quantity_milli')->nullable();
            $table->integer('yield_count')->nullable();
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->unique(['service_id', 'product_id']);
            $table->index(['product_id']);
        });
        DB::statement("ALTER TABLE service_supplies ADD CONSTRAINT service_supplies_check CHECK (
            (mode = 'quantity' AND quantity_milli BETWEEN 1 AND 100000 AND yield_count IS NULL)
            OR (mode = 'yield' AND yield_count BETWEEN 1 AND 10000 AND quantity_milli IS NULL))");

        Schema::table('tab_items', function (Blueprint $table) {
            $table->bigInteger('material_cost_cents')->nullable();
        });
        DB::statement('ALTER TABLE tab_items ADD CONSTRAINT tab_items_material_check CHECK (material_cost_cents IS NULL OR material_cost_cents BETWEEN 0 AND 100000000)');

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tab_items DROP CONSTRAINT IF EXISTS tab_items_material_check');
        Schema::table('tab_items', fn (Blueprint $table) => $table->dropColumn('material_cost_cents'));
        Schema::dropIfExists('service_supplies');
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_check');
        DB::statement('UPDATE products SET price_cents = 1 WHERE price_cents IS NULL');
        DB::statement('ALTER TABLE products ALTER COLUMN price_cents SET NOT NULL');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('usage'));
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_check CHECK (price_cents BETWEEN 1 AND 1000000
            AND (cost_cents IS NULL OR cost_cents BETWEEN 0 AND 1000000) AND status IN ('active', 'inactive'))");
    }
};
