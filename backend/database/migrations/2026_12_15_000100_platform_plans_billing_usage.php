<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1.38: Painel BarberVix gerencia clientes: planos com limites, assinatura, cobranças mensais
 * (registro manual, pronto para gateway) e consumo diário por barbearia (só contagens).
 * Tabelas do banco central (nos bancos das barbearias ficam vazias, como as demais centrais).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 60)->unique();
            $table->bigInteger('monthly_price_cents');
            $table->unsignedInteger('max_units')->nullable(); // null = sem limite
            $table->unsignedInteger('max_professionals')->nullable();
            $table->unsignedInteger('max_storage_mb')->nullable();
            $table->unsignedInteger('max_emails_month')->nullable();
            $table->boolean('includes_customization')->default(false);
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUuid('plan_id')->constrained()->restrictOnDelete();
            $table->bigInteger('price_cents')->nullable(); // preço próprio; null = do plano
            $table->unsignedTinyInteger('billing_day');
            $table->date('starts_on'); // primeiro dia do mês de início da cobrança
            $table->date('grace_until')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestampsTz();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->date('period'); // primeiro dia do mês cobrado
            $table->string('plan_name', 60);
            $table->bigInteger('amount_cents');
            $table->date('due_on');
            $table->string('status', 10)->default('open'); // open | paid | void
            $table->date('paid_on')->nullable();
            $table->string('method', 20)->nullable();
            $table->string('reference', 120)->nullable();
            $table->string('void_reason', 200)->nullable();
            // F8: preparado para gateway; nada preenche nesta entrega.
            $table->string('gateway', 30)->nullable();
            $table->string('gateway_reference', 120)->nullable();
            $table->string('payment_url', 500)->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'period']);
            $table->index(['status', 'due_on']);
        });

        Schema::create('organization_usage_daily', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('api_requests')->default(0);
            $table->unsignedInteger('site_views')->default(0);
            $table->unsignedInteger('active_users')->default(0);
            $table->unsignedInteger('emails_sent')->default(0);
            // Retratos do dia (U4–U6); null = ainda não medido.
            $table->bigInteger('storage_bytes')->nullable();
            $table->bigInteger('database_bytes')->nullable();
            $table->unsignedInteger('units')->nullable();
            $table->unsignedInteger('professionals')->nullable();
            $table->unsignedInteger('appointments_month')->nullable();
            $table->unsignedInteger('tabs_closed_month')->nullable();
            $table->primary(['organization_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_usage_daily');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');
    }
};
