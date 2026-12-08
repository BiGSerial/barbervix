<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('slug', 60)->unique();
            $table->string('status', 20)->default('active');
            $table->timestampsTz();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            // Fuso IANA da unidade: datas são gravadas em UTC e exibidas neste fuso.
            $table->string('timezone', 64)->default('America/Sao_Paulo');
            $table->string('phone', 20)->nullable();
            $table->string('address_line', 200)->nullable();
            $table->string('city', 80)->nullable();
            $table->char('state', 2)->nullable();
            // Coordenadas da UNIDADE (não de pessoas) e raio de check-in pelo app.
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->unsignedSmallInteger('checkin_radius_m')->default(150);
            $table->string('status', 20)->default('active');
            $table->timestampsTz();

            $table->unique(['organization_id', 'name']);
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40);
            $table->string('name', 80);
            $table->boolean('is_system')->default(false);
            $table->jsonb('permissions');
            $table->timestampsTz();

            $table->unique(['organization_id', 'key']);
        });

        Schema::create('memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('role_id')->constrained()->restrictOnDelete();
            // true = acesso a todas as unidades (atuais e futuras) da organização.
            $table->boolean('all_units')->default(false);
            $table->string('status', 20)->default('active');
            $table->timestampsTz();

            $table->unique(['organization_id', 'user_id']);
        });

        Schema::create('membership_units', function (Blueprint $table) {
            $table->foreignUuid('membership_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->primary(['membership_id', 'unit_id']);
        });

        // Coerência de tenant no banco: o papel precisa ser da mesma organização do vínculo.
        DB::statement('ALTER TABLE roles ADD CONSTRAINT roles_id_org_unique UNIQUE (id, organization_id)');
        DB::statement('ALTER TABLE memberships ADD CONSTRAINT memberships_role_same_org
            FOREIGN KEY (role_id, organization_id) REFERENCES roles (id, organization_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_units');
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('units');
        Schema::dropIfExists('organizations');
    }
};
