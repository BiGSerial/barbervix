<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use App\Domain\Cash\PaymentMethodDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Caixa e pagamentos apenas registrados (entrega 1.7, ADR-0006). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('name', 30);
            $table->string('kind', 10);
            $table->boolean('active')->default(true);
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->unique(['unit_id', 'name']);
        });
        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_kind_check CHECK (kind IN ('cash', 'pix', 'debit', 'credit', 'other'))");
        DB::statement("CREATE UNIQUE INDEX payment_methods_one_cash ON payment_methods (unit_id) WHERE kind = 'cash'");

        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('status', 10)->default('open');
            $table->bigInteger('opening_cents');
            $table->foreignUuid('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('opened_at');
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->uuid('close_request_id')->nullable()->unique();
            $table->timestampsTz();
            $table->index(['unit_id', 'opened_at']);
        });
        DB::statement("ALTER TABLE cash_sessions ADD CONSTRAINT cash_sessions_check CHECK (status IN ('open', 'closed') AND opening_cents BETWEEN 0 AND 1000000)");
        DB::statement("CREATE UNIQUE INDEX cash_sessions_one_open ON cash_sessions (unit_id) WHERE status = 'open'");

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('cash_session_id')->constrained()->restrictOnDelete();
            $table->string('kind', 12);
            $table->bigInteger('amount_cents');
            $table->string('reason', 200);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
        });
        DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_check CHECK (kind IN ('supply', 'withdrawal') AND amount_cents BETWEEN 1 AND 1000000)");

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('cash_session_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('tab_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('payment_method_id')->constrained()->restrictOnDelete();
            $table->string('method_name', 30);
            $table->string('method_kind', 10);
            $table->string('kind', 10)->default('payment');
            $table->bigInteger('amount_cents');
            $table->bigInteger('received_cents')->nullable();
            $table->bigInteger('change_cents')->default(0);
            $table->string('reference', 20)->nullable();
            $table->uuid('reversal_of')->nullable();
            $table->uuid('request_id');
            $table->string('reason', 200)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
            $table->index('request_id');
            $table->index(['cash_session_id', 'payment_method_id']);
            $table->index('tab_id');
        });
        Schema::table('payments', fn (Blueprint $table) => $table->foreign('reversal_of')->references('id')->on('payments')->restrictOnDelete());
        DB::statement(<<<'SQL'
            ALTER TABLE payments ADD CONSTRAINT payments_check CHECK (
                (kind = 'payment' AND amount_cents > 0 AND reversal_of IS NULL)
                OR (kind = 'reversal' AND amount_cents < 0 AND reversal_of IS NOT NULL)
            )
        SQL);
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_change_check CHECK (change_cents >= 0 AND (received_cents IS NULL OR received_cents = amount_cents + change_cents))');
        // Cada pagamento só pode ser estornado uma vez.
        DB::statement('CREATE UNIQUE INDEX payments_reversed_once ON payments (reversal_of) WHERE reversal_of IS NOT NULL');

        Schema::create('cash_session_counts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('cash_session_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('payment_method_id')->constrained()->restrictOnDelete();
            $table->string('method_name', 30);
            $table->string('method_kind', 10);
            $table->bigInteger('expected_cents');
            $table->bigInteger('informed_cents');
            $table->bigInteger('difference_cents');
            $table->string('justification', 200)->nullable();
            $table->unique(['cash_session_id', 'payment_method_id']);
        });

        Schema::table('tabs', function (Blueprint $table) {
            $table->timestampTz('paid_at')->nullable();
            $table->foreignUuid('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->bigInteger('paid_total_cents')->nullable();
            $table->uuid('paid_request_id')->nullable()->unique();
        });

        foreach (DB::table('units')->get(['id', 'organization_id']) as $unit) {
            PaymentMethodDefaults::insertFor((string) $unit->organization_id, (string) $unit->id);
        }

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('tabs', fn (Blueprint $table) => $table->dropColumn(['paid_at', 'paid_by', 'paid_total_cents', 'paid_request_id']));
        Schema::dropIfExists('cash_session_counts');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('cash_sessions');
        Schema::dropIfExists('payment_methods');
    }
};
