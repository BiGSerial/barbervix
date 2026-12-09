<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 1.20: custo por embalagem, preço pela margem e regras de preço da barbearia. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->jsonb('pricing')->nullable(); // regras de preço (R9); vazio = padrões
        });
        Schema::table('products', function (Blueprint $table) {
            $table->string('pricing', 10)->default('fixed');
            $table->smallInteger('markup_percent')->nullable(); // vazio = margem padrão da barbearia
            $table->integer('package_units')->nullable();
            $table->string('package_label', 30)->nullable();
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->integer('package_count')->nullable();
            $table->integer('package_units')->nullable();
            $table->bigInteger('package_cost_cents')->nullable();
            $table->string('cost_mode', 8)->nullable(); // package (N embalagens) | total (valor total das unidades)
        });
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_pricing_check CHECK (pricing IN ('fixed','markup'))");
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_markup_check CHECK (markup_percent IS NULL OR markup_percent BETWEEN 0 AND 1000)');
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_package_check CHECK (package_units IS NULL OR package_units BETWEEN 1 AND 10000)');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_package_check CHECK ((package_count IS NULL) = (package_units IS NULL) AND (cost_mode IS NULL OR cost_mode IN ('package','total')))");
    }

    public function down(): void
    {
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn(['package_count', 'package_units', 'package_cost_cents', 'cost_mode']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['pricing', 'markup_percent', 'package_units', 'package_label']));
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn('pricing'));
    }
};
