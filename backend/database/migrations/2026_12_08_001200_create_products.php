<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Produtos, estoque por unidade e venda na comanda (entrega 1.10). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->string('barcode', 64)->nullable();
            $table->string('barcode_key', 64)->nullable();
            $table->bigInteger('price_cents');
            $table->bigInteger('cost_cents')->nullable();
            $table->string('status', 10)->default('active');
            $table->timestampsTz();
            $table->unique(['organization_id', 'barcode_key']);
        });
        DB::statement('CREATE UNIQUE INDEX products_org_name_unique ON products (organization_id, lower(name))');
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_check CHECK (price_cents BETWEEN 1 AND 1000000
            AND (cost_cents IS NULL OR cost_cents BETWEEN 0 AND 1000000) AND status IN ('active', 'inactive'))");

        Schema::create('product_stocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->integer('quantity')->default(0);
            $table->integer('min_quantity')->default(0);
            $table->timestampsTz();
            $table->unique(['product_id', 'unit_id']);
            $table->index(['unit_id']);
        });
        DB::statement('ALTER TABLE product_stocks ADD CONSTRAINT product_stocks_check CHECK (quantity BETWEEN 0 AND 99999 AND min_quantity BETWEEN 0 AND 9999)');

        Schema::table('tab_items', function (Blueprint $table) {
            $table->string('kind', 10)->default('service');
            $table->foreignUuid('product_id')->nullable()->constrained()->restrictOnDelete();
        });
        DB::statement('ALTER TABLE tab_items ALTER COLUMN service_id DROP NOT NULL');
        DB::statement('ALTER TABLE tab_items ALTER COLUMN professional_id DROP NOT NULL');
        DB::statement("ALTER TABLE tab_items ADD CONSTRAINT tab_items_kind_check CHECK (
            (kind = 'service' AND service_id IS NOT NULL AND product_id IS NULL AND professional_id IS NOT NULL)
            OR (kind = 'product' AND product_id IS NOT NULL AND service_id IS NULL))");

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('product_id')->constrained()->restrictOnDelete();
            $table->string('kind', 12);
            $table->integer('quantity');
            $table->integer('balance_after');
            $table->bigInteger('unit_cost_cents')->nullable();
            $table->string('reason', 200)->nullable();
            $table->foreignUuid('tab_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('tab_item_id')->nullable(); // o item pode ser removido da comanda; a movimentação fica
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->index(['product_id', 'unit_id', 'created_at']);
            $table->index(['tab_item_id']);
        });
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_check CHECK (
            kind IN ('entry', 'count', 'loss', 'sale', 'sale_return') AND quantity <> 0 AND balance_after BETWEEN 0 AND 99999
            AND (unit_cost_cents IS NULL OR unit_cost_cents BETWEEN 0 AND 1000000)
            AND ((kind IN ('entry', 'sale_return') AND quantity > 0) OR (kind IN ('loss', 'sale') AND quantity < 0) OR kind = 'count'))");

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        DB::statement('ALTER TABLE tab_items DROP CONSTRAINT IF EXISTS tab_items_kind_check');
        Schema::table('tab_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn('kind');
        });
        Schema::dropIfExists('product_stocks');
        Schema::dropIfExists('products');
    }
};
