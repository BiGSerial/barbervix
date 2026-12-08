<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Convite de equipe (1.1c): o vínculo só existe depois que a pessoa aceita.
        Schema::create('member_invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // E-mail é dado pessoal: cifrado + índice cego (HMAC), como em users.
            $table->text('email');
            $table->char('email_hash', 64);
            $table->foreignUuid('role_id')->constrained()->restrictOnDelete();
            $table->boolean('all_units')->default(false);
            // Só o hash SHA-256 do código do link; o código em si nunca é gravado.
            $table->char('token_hash', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->timestampTz('expires_at');
            $table->foreignUuid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('membership_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'status']);
            $table->index(['email_hash', 'status']);
        });

        Schema::create('member_invitation_units', function (Blueprint $table) {
            $table->foreignUuid('member_invitation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->primary(['member_invitation_id', 'unit_id']);
        });

        // Um convite pendente por e-mail em cada barbearia.
        DB::statement("CREATE UNIQUE INDEX member_invitations_one_pending
            ON member_invitations (organization_id, email_hash) WHERE status = 'pending'");
        // O perfil precisa ser da mesma barbearia do convite.
        DB::statement('ALTER TABLE member_invitations ADD CONSTRAINT member_invitations_role_same_org
            FOREIGN KEY (role_id, organization_id) REFERENCES roles (id, organization_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('member_invitation_units');
        Schema::dropIfExists('member_invitations');
    }
};
