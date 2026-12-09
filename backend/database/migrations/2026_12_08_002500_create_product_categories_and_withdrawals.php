<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** 1.20b: categorias de produto e retirada pelo profissional (cobrada ou material da barbearia). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 40);
            $table->smallInteger('position')->default(0);
            $table->string('status', 10)->default('active');
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX product_categories_name_unique ON product_categories (organization_id, lower(name))');
        DB::statement("ALTER TABLE product_categories ADD CONSTRAINT product_categories_status_check CHECK (status IN ('active','inactive'))");

        Schema::table('products', function (Blueprint $table) {
            $table->foreignUuid('category_id')->nullable()->constrained('product_categories')->restrictOnDelete();
            $table->string('staff_withdrawal', 8)->default('charged');
        });
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_staff_withdrawal_check CHECK (staff_withdrawal IN ('charged','free'))");
        DB::statement("UPDATE products SET staff_withdrawal = 'free' WHERE usage = 'supply'");

        Schema::table('professional_consumptions', function (Blueprint $table) {
            $table->boolean('charged')->default(true); // false = material da barbearia (sem valor, fora do acerto)
        });
        DB::statement('ALTER TABLE professional_consumptions ADD CONSTRAINT professional_consumptions_charged_check CHECK (charged OR total_cents = 0)');

        // C1: as barbearias que já existem recebem Bar, Loja e Insumo; insumos vão para Insumo.
        foreach (DB::table('organizations')->pluck('id') as $org) {
            foreach (['Bar', 'Loja', 'Insumo'] as $i => $name) {
                $id = (string) Str::uuid7();
                DB::table('product_categories')->insert(['id' => $id, 'organization_id' => $org, 'name' => $name, 'position' => $i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
                if ($name === 'Insumo') {
                    DB::table('products')->where('organization_id', $org)->where('usage', 'supply')->update(['category_id' => $id]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('professional_consumptions', fn (Blueprint $t) => $t->dropColumn('charged'));
        Schema::table('products', function (Blueprint $t) {
            $t->dropConstrainedForeignId('category_id');
            $t->dropColumn('staff_withdrawal');
        });
        Schema::dropIfExists('product_categories');
    }
};
