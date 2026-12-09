<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0008 (fase S2):
 * - índice central de vínculos e convites, para o login e o /me sem abrir o banco de cada barbearia;
 * - no banco da barbearia, `users` vira espelho de perfil (só id e nome, sem e-mail nem senha).
 * O central continua exigindo e-mail e senha de toda conta que não é espelho.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('mirror')->default(false);
            $table->text('email')->nullable()->change();
            $table->char('email_hash', 64)->nullable()->change();
            $table->string('password')->nullable()->change();
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_account_or_mirror_check CHECK (mirror OR (email IS NOT NULL AND email_hash IS NOT NULL AND password IS NOT NULL))');
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_mirror_without_credentials_check CHECK (NOT mirror OR (email IS NULL AND email_hash IS NULL AND password IS NULL))');

        Schema::create('organization_user', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('membership_id')->unique();
            $table->string('status', 20);
            $table->timestampsTz();
            $table->primary(['organization_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('invitation_index', function (Blueprint $table) {
            $table->uuid('invitation_id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->char('email_hash', 64)->index();
            $table->string('status', 20);
            $table->timestampTz('expires_at');
            $table->timestampsTz();
        });

        // Banco único (ou central): o índice nasce com o que já existe.
        if (! str_starts_with((string) DB::connection()->getDatabaseName(), 'bv_t_')) {
            DB::statement('INSERT INTO organization_user (organization_id, user_id, membership_id, status, created_at, updated_at)
                SELECT organization_id, user_id, id, status, now(), now() FROM memberships ON CONFLICT DO NOTHING');
            DB::statement('INSERT INTO invitation_index (invitation_id, organization_id, email_hash, status, expires_at, created_at, updated_at)
                SELECT id, organization_id, email_hash, status, expires_at, now(), now() FROM member_invitations ON CONFLICT DO NOTHING');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_index');
        Schema::dropIfExists('organization_user');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_mirror_without_credentials_check');
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_account_or_mirror_check');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('mirror'));
    }
};
