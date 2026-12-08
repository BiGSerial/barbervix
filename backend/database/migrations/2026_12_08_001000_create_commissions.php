<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Comissão básica (entrega 1.8). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('service_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 10);
            $table->integer('percent_bp')->nullable();
            $table->bigInteger('amount_cents')->nullable();
            $table->boolean('pays_courtesy')->default(false);
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'valid_from']);
        });
        DB::statement("ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_value_check CHECK (
            (type = 'percent' AND percent_bp BETWEEN 1 AND 10000 AND amount_cents IS NULL)
            OR (type = 'fixed' AND amount_cents BETWEEN 1 AND 1000000 AND percent_bp IS NULL))");
        DB::statement('ALTER TABLE commission_rules ADD CONSTRAINT commission_rules_period_check CHECK (valid_until IS NULL OR valid_until >= valid_from)');

        Schema::create('commission_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('tab_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('tab_item_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('cash_session_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->string('item_name', 80);
            $table->foreignUuid('rule_id')->nullable()->constrained('commission_rules')->nullOnDelete();
            $table->string('rule_label', 120);
            $table->string('rule_type', 10)->nullable();
            $table->integer('percent_bp')->nullable();
            $table->bigInteger('rule_amount_cents')->nullable();
            $table->bigInteger('base_cents');
            $table->bigInteger('amount_cents');
            $table->string('status', 10);
            $table->uuid('reversal_of')->nullable();
            $table->timestampTz('released_at')->nullable();
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'business_date']);
            $table->index(['professional_id', 'business_date']);
            $table->index(['cash_session_id', 'status']);
        });
        Schema::table('commission_entries', function (Blueprint $table) {
            $table->foreign('reversal_of')->references('id')->on('commission_entries')->restrictOnDelete();
            $table->unique('reversal_of');
        });
        DB::statement("ALTER TABLE commission_entries ADD CONSTRAINT commission_entries_status_check CHECK (status IN ('expected', 'released', 'cancelled'))");
        DB::statement('ALTER TABLE commission_entries ADD CONSTRAINT commission_entries_sign_check CHECK ((reversal_of IS NULL AND amount_cents >= 0) OR (reversal_of IS NOT NULL AND amount_cents <= 0))');

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_entries');
        Schema::dropIfExists('commission_rules');
    }
};
