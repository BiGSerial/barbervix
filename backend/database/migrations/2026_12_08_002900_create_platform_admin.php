<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** S3: administradores e auditoria da plataforma (central), limite de unidades e suspensão. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_admins', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestampTz('granted_at');
        });

        Schema::create('platform_audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 60);
            $table->foreignUuid('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('data')->nullable();
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'created_at']);
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->unsignedSmallInteger('unit_limit')->nullable(); // null = sem limite
            $table->string('suspension_reason', 200)->nullable();
            $table->timestampTz('suspended_at')->nullable();
            // dono a vincular quando o banco ficar pronto (repetir a criação depois de falha)
            $table->foreignUuid('provision_owner_id')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::statement('ALTER TABLE organizations ADD CONSTRAINT organizations_unit_limit_check CHECK (unit_limit IS NULL OR unit_limit BETWEEN 1 AND 500)');
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('provision_owner_id');
            $t->dropColumn(['unit_limit', 'suspension_reason', 'suspended_at']);
        });
        Schema::dropIfExists('platform_audit_logs');
        Schema::dropIfExists('platform_admins');
    }
};
