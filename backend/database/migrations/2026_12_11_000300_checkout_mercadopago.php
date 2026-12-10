<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobrança externa com Mercado Pago (1.33b–e), atrás de chaves desligadas. A conta é do
 * estabelecimento (OAuth); o BarberVix só cria, consulta e cancela ordens. Sem split, taxa,
 * carteira, transferência ou reembolso por API.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Pedido de autorização OAuth em andamento: state de uso único ligado a barbearia, pessoa e ambiente.
        Schema::create('payment_oauth_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('environment', 12);
            $table->char('state_hash', 64)->unique();   // SHA-256 do state (o valor só vai na URL)
            $table->text('code_verifier');              // PKCE, cifrado
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at');
        });

        // Conta do estabelecimento na operadora. Tokens cifrados com chave própria (CHECKOUT_TOKEN_KEY).
        Schema::create('payment_provider_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('provider', 20);
            $table->string('environment', 12);          // sandbox | production
            $table->string('external_user_id', 40);     // user_id da conta autorizada
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->string('scope', 200)->nullable();
            $table->boolean('live_mode')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->string('status', 12)->default('active'); // active, expired, revoked
            $table->string('last_error', 200)->nullable();
            $table->foreignUuid('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('refreshed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE payment_provider_accounts ADD CONSTRAINT payment_provider_accounts_status CHECK (status IN ('active','expired','revoked'))");
        DB::statement("CREATE UNIQUE INDEX payment_provider_accounts_one_active ON payment_provider_accounts (organization_id, provider, environment) WHERE status <> 'revoked'");
        // mesma conta da operadora não fica ligada a duas barbearias (no banco compartilhado)
        DB::statement("CREATE UNIQUE INDEX payment_provider_accounts_external ON payment_provider_accounts (provider, environment, external_user_id) WHERE status <> 'revoked'");

        // Loja/caixa da conta ligados a uma unidade (QR dinâmico e Point dependem deles).
        Schema::create('payment_unit_bindings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('account_id')->constrained('payment_provider_accounts')->restrictOnDelete();
            $table->foreignUuid('unit_id')->unique()->constrained()->restrictOnDelete();
            $table->string('external_store_id', 60)->nullable();
            $table->string('store_id', 40)->nullable();
            $table->string('external_pos_id', 60)->nullable();
            $table->string('pos_id', 40)->nullable();
            $table->timestampsTz();
        });

        // Maquininhas da conta, ligadas a uma unidade. Reserva exclusiva: uma tentativa por vez.
        Schema::create('payment_terminals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('account_id')->constrained('payment_provider_accounts')->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_id', 80);
            $table->string('label', 60);
            $table->string('operating_mode', 20)->nullable();
            $table->string('status', 12)->default('available'); // available, reserved, busy, offline, unknown, disabled
            $table->uuid('current_attempt_id')->nullable()->unique();
            $table->timestampTz('reserved_until')->nullable();
            $table->timestampsTz();
            $table->unique(['account_id', 'external_id']);
        });
        DB::statement("ALTER TABLE payment_terminals ADD CONSTRAINT payment_terminals_status CHECK (status IN ('available','reserved','busy','offline','unknown','disabled'))");

        Schema::table('checkout_attempts', function (Blueprint $table) {
            $table->foreignUuid('account_id')->nullable()->constrained('payment_provider_accounts')->restrictOnDelete();
            $table->foreignUuid('terminal_id')->nullable()->constrained('payment_terminals')->nullOnDelete();
            $table->string('origin', 12)->default('staff');  // staff | customer (self-checkout)
            $table->text('qr_data')->nullable();             // QR/Pix copia e cola devolvido pela operadora, cifrado
            $table->string('external_payment_id', 80)->nullable();
            $table->text('payer_email')->nullable();         // Pix: exigido pela operadora; cifrado e apagado assim que a ordem existe
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('checked_at')->nullable();
            $table->unsignedSmallInteger('checks')->default(0);
        });
        DB::statement('ALTER TABLE checkout_attempts ALTER COLUMN channel TYPE varchar(12)');
        DB::statement('ALTER TABLE checkout_attempts DROP CONSTRAINT checkout_attempts_status');
        DB::statement("ALTER TABLE checkout_attempts ADD CONSTRAINT checkout_attempts_status CHECK (status IN ('queued','pending','unknown','approved','rejected','cancelled','expired','exception'))");
        DB::statement('DROP INDEX checkout_attempts_active_tab');
        DB::statement("CREATE UNIQUE INDEX checkout_attempts_active_tab ON checkout_attempts (tab_id) WHERE status IN ('queued','pending','unknown')");

        // Roteamento no banco CENTRAL (webhook chega sem barbearia): conta/ordem externa → barbearia.
        // Também impede a mesma conta da operadora em duas barbearias. Sem dado pessoal.
        Schema::create('payment_routes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 20);
            $table->string('environment', 12);
            $table->string('kind', 10);          // account | order
            $table->string('external_id', 80);
            $table->uuid('organization_id');
            $table->timestampTz('created_at');
            $table->unique(['provider', 'environment', 'kind', 'external_id']);
        });

        // Caixa de entrada de notificações (CENTRAL): só campos de roteamento, nunca o corpo inteiro.
        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 20);
            $table->string('topic', 40);
            $table->string('resource_id', 80);
            $table->string('request_id', 80)->nullable();
            $table->string('external_user_id', 40)->nullable();
            $table->boolean('signature_valid');
            $table->string('outcome', 20)->default('received'); // received, processed, ignored, rejected
            $table->uuid('organization_id')->nullable(); // descoberto pela tentativa, nunca pelo corpo
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();
            $table->unique(['provider', 'topic', 'resource_id', 'request_id']);
        });

        // Link do autoatendimento: individual, curto, revogável, preso à comanda e à versão.
        Schema::create('checkout_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('tab_id')->constrained()->restrictOnDelete();
            $table->integer('tab_version');
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        RoleGrants::grant(['owner' => ['checkout.integrations'], 'manager' => ['checkout.integrations']]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['checkout.integrations']);
        Schema::dropIfExists('checkout_links');
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_routes');
        DB::statement('DROP INDEX IF EXISTS checkout_attempts_active_tab');
        DB::statement("DELETE FROM checkout_attempts WHERE status IN ('queued','unknown')");
        DB::statement('ALTER TABLE checkout_attempts DROP CONSTRAINT checkout_attempts_status');
        DB::statement("ALTER TABLE checkout_attempts ADD CONSTRAINT checkout_attempts_status CHECK (status IN ('pending','approved','rejected','cancelled','expired','exception'))");
        DB::statement("CREATE UNIQUE INDEX checkout_attempts_active_tab ON checkout_attempts (tab_id) WHERE status = 'pending'");
        Schema::table('checkout_attempts', fn (Blueprint $t) => $t->dropConstrainedForeignId('terminal_id'));
        Schema::table('checkout_attempts', fn (Blueprint $t) => $t->dropConstrainedForeignId('account_id'));
        Schema::table('checkout_attempts', fn (Blueprint $t) => $t->dropColumn(['origin', 'qr_data', 'external_payment_id', 'payer_email', 'submitted_at', 'checked_at', 'checks']));
        Schema::dropIfExists('payment_terminals');
        Schema::dropIfExists('payment_unit_bindings');
        Schema::dropIfExists('payment_provider_accounts');
        Schema::dropIfExists('payment_oauth_states');
    }
};
