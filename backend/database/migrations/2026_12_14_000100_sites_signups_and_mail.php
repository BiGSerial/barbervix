<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1.37: e-mail transacional, páginas públicas e cadastros.
 *
 * Central: fichas de e-mail (confirmação e nova senha), pedidos de cadastro de barbearia e pedidos
 * para entrar numa equipe. Barbearia: chaves da página pública e a origem do cadastro do cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('purpose', 30); // account_signup | password_reset | client_signup | client_login
            $table->string('token_hash', 64)->unique(); // sha256: a ficha em si só existe no e-mail
            $table->foreignUuid('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('payload')->nullable(); // cifrado (nome, e-mail, telefone, hash da senha)
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at');
            $table->index(['purpose', 'expires_at']);
        });

        // Área do cliente (1.37): sessão própria, separada da equipe, por cookie HttpOnly.
        Schema::create('client_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_id'); // no banco da barbearia
            $table->string('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'client_id']);
        });

        Schema::create('organization_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('subdomain', 40);
            $table->string('city', 80)->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignUuid('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->string('reason', 200)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });
        DB::statement("CREATE UNIQUE INDEX organization_requests_one_pending ON organization_requests (user_id) WHERE status = 'pending'");

        Schema::create('join_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('message', 200)->nullable();
            $table->string('status', 20)->default('pending'); // pending | accepted | rejected | cancelled
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->uuid('membership_id')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("CREATE UNIQUE INDEX join_requests_one_pending ON join_requests (user_id, organization_id) WHERE status = 'pending'");

        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('site_enabled')->default(true);
            $table->boolean('site_show_prices')->default(true);
            $table->boolean('site_client_signup')->default(true);
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->timestampTz('site_signup_at')->nullable(); // cadastrou-se pela página da barbearia
            $table->timestampTz('contact_consent_at')->nullable(); // aceitou receber avisos dos atendimentos
            $table->timestampTz('deletion_requested_at')->nullable(); // pediu exclusão pela área do cliente
        });
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $t) => $t->dropColumn(['site_signup_at', 'contact_consent_at', 'deletion_requested_at']));
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn(['site_enabled', 'site_show_prices', 'site_client_signup']));
        Schema::dropIfExists('join_requests');
        Schema::dropIfExists('organization_requests');
        Schema::dropIfExists('client_sessions');
        Schema::dropIfExists('email_tokens');
    }
};
