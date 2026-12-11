<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Painel da TV animado (1.35):
 * - promoções que a TV alterna quando não há chamada (sem dado pessoal);
 * - foto do cliente no painel, só com o consentimento registrado (quem registrou e quando).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('display_promotions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained()->restrictOnDelete(); // vazio = todas as unidades
            $table->string('title', 60);
            $table->string('body', 160)->nullable();
            $table->string('highlight', 30)->nullable();
            $table->string('image_path')->nullable();
            $table->timestampTz('image_updated_at')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->smallInteger('position')->default(0);
            $table->string('status', 10)->default('active');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE display_promotions ADD CONSTRAINT display_promotions_status CHECK (status IN ('active','inactive'))");
        DB::statement('ALTER TABLE display_promotions ADD CONSTRAINT display_promotions_period CHECK (ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on)');

        Schema::table('clients', function (Blueprint $table) {
            $table->string('photo_path')->nullable();
            $table->timestampTz('photo_updated_at')->nullable();
            $table->timestampTz('photo_consent_at')->nullable();
            $table->foreignUuid('photo_consent_by')->nullable()->constrained('users')->nullOnDelete();
        });
        // Sem consentimento não há foto (e vice-versa).
        DB::statement('ALTER TABLE clients ADD CONSTRAINT clients_photo_consent CHECK ((photo_path IS NULL) = (photo_consent_at IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE clients DROP CONSTRAINT IF EXISTS clients_photo_consent');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('photo_consent_by');
            $table->dropColumn(['photo_path', 'photo_updated_at', 'photo_consent_at']);
        });
        Schema::dropIfExists('display_promotions');
    }
};
