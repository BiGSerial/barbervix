<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Comanda do atendimento (entrega 1.6). Totais são sempre recalculados no servidor. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('visit_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUuid('appointment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('walk_in_name', 40)->nullable();
            $table->foreignUuid('professional_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->integer('number');
            $table->string('status', 16)->default('open');
            $table->bigInteger('discount_cents')->default(0);
            $table->string('discount_reason', 200)->nullable();
            $table->bigInteger('surcharge_cents')->default(0);
            $table->string('surcharge_reason', 200)->nullable();
            $table->integer('version')->default(1);
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 200)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['unit_id', 'business_date', 'number']);
            $table->index(['unit_id', 'business_date', 'status']);
        });
        DB::statement("ALTER TABLE tabs ADD CONSTRAINT tabs_status_check CHECK (status IN ('open', 'closed', 'paid', 'cancelled'))");
        DB::statement('ALTER TABLE tabs ADD CONSTRAINT tabs_money_check CHECK (discount_cents >= 0 AND surcharge_cents BETWEEN 0 AND 1000000 AND number > 0 AND version > 0)');

        Schema::create('tab_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tab_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('service_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->bigInteger('price_cents');
            $table->smallInteger('quantity')->default(1);
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->bigInteger('discount_cents')->default(0);
            $table->boolean('courtesy')->default(false);
            $table->string('adjust_reason', 200)->nullable();
            $table->smallInteger('position')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE tab_items ADD CONSTRAINT tab_items_check CHECK (price_cents >= 0 AND quantity BETWEEN 1 AND 10 AND discount_cents >= 0 AND discount_cents <= price_cents * quantity)');

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tab_items');
        Schema::dropIfExists('tabs');
    }
};
