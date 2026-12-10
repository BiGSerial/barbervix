<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobrança externa (1.33a): tentativa iniciada pelo servidor junto a um provedor. Nesta entrega o único
 * provedor é o SIMULADOR (sem operadora real). A baixa da comanda só acontece com a confirmação
 * consultada pelo backend, nunca pelo que o navegador ou o cliente informam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('tab_id')->constrained()->restrictOnDelete();
            $table->integer('tab_version');
            $table->string('provider', 20);
            $table->string('environment', 12);
            $table->string('channel', 10);
            $table->foreignUuid('payment_method_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->string('status', 12)->default('pending');
            $table->string('external_id', 80)->nullable();
            $table->string('provider_status', 40)->nullable();
            $table->uuid('idempotency_key')->unique();
            $table->uuid('settle_request_id')->unique();
            $table->string('exception_reason', 200)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['unit_id', 'created_at']);
        });
        DB::statement("ALTER TABLE checkout_attempts ADD CONSTRAINT checkout_attempts_status CHECK (status IN ('pending','approved','rejected','cancelled','expired','exception'))");
        DB::statement("CREATE UNIQUE INDEX checkout_attempts_active_tab ON checkout_attempts (tab_id) WHERE status = 'pending'");
        DB::statement('CREATE UNIQUE INDEX checkout_attempts_external ON checkout_attempts (provider, environment, external_id) WHERE external_id IS NOT NULL');

        // Estado do simulador (substitui a "operadora" em desenvolvimento). Nunca usado em produção.
        Schema::create('checkout_simulated_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('external_id', 80)->unique();
            $table->uuid('idempotency_key')->unique();
            $table->bigInteger('amount_cents');
            $table->string('status', 20)->default('at_terminal');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_simulated_orders');
        Schema::dropIfExists('checkout_attempts');
    }
};
