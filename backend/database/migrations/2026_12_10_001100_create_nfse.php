<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NFS-e Nacional, 1.32a: perfil fiscal por CNPJ, numeração da DPS e rascunhos validados no XSD 1.02.
 * Sem assinatura nem transmissão nesta entrega (aguardam certificado e homologação).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->unique()->constrained()->restrictOnDelete();
            $table->string('environment', 12)->default('homologation');
            $table->string('series', 5)->nullable();
            $table->char('op_simp_nac', 1)->nullable();      // 1 não optante, 2 MEI, 3 ME/EPP
            $table->char('reg_ap_trib_sn', 1)->nullable();   // só com op_simp_nac = 3
            $table->char('reg_esp_trib', 1)->default('0');
            $table->char('national_service_code', 6)->nullable(); // cTribNac
            $table->char('municipal_service_code', 3)->nullable(); // cTribMun
            $table->string('service_description', 200)->nullable();
            $table->char('trib_issqn', 1)->default('1');
            $table->char('ret_issqn', 1)->default('1');
            $table->integer('iss_rate_bp')->nullable(); // pAliq em centésimos de ponto percentual
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE nfse_profiles ADD CONSTRAINT nfse_profiles_env CHECK (environment IN ('homologation','production'))");
        DB::statement("ALTER TABLE nfse_profiles ADD CONSTRAINT nfse_profiles_series CHECK (series IS NULL OR series ~ '^([0-9]{1,4}|[0-8][0-9]{4})$')");

        Schema::create('nfse_dps_sequences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->constrained()->restrictOnDelete();
            $table->string('environment', 12);
            $table->string('series', 5);
            $table->bigInteger('last_number')->default(0);
            $table->timestampsTz();
            $table->unique(['fiscal_entity_id', 'environment', 'series']);
        });

        Schema::create('nfse_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('tab_id')->constrained()->restrictOnDelete();
            $table->string('environment', 12);
            $table->string('series', 5);
            $table->bigInteger('number');
            $table->string('dps_id', 45)->unique();
            $table->date('competence');
            $table->string('status', 12)->default('prepared'); // prepared, discarded
            $table->bigInteger('service_cents');
            $table->bigInteger('discount_cents')->default(0);
            $table->string('schema_version', 8);
            $table->text('xml');
            $table->char('xml_sha256', 64);
            $table->string('discard_reason', 200)->nullable();
            $table->foreignUuid('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('discarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('discarded_at')->nullable();
            $table->timestampsTz();
            $table->unique(['fiscal_entity_id', 'environment', 'series', 'number']);
            $table->index(['fiscal_entity_id', 'competence']);
        });
        DB::statement("ALTER TABLE nfse_documents ADD CONSTRAINT nfse_documents_status CHECK (status IN ('prepared','discarded'))");
        DB::statement("CREATE UNIQUE INDEX nfse_documents_active_tab ON nfse_documents (tab_id) WHERE status <> 'discarded'");

        RoleGrants::grant([
            'owner' => ['nfse.view', 'nfse.manage'],
            'manager' => ['nfse.view', 'nfse.manage'],
            'accountant' => ['nfse.view'],
        ]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['nfse.view', 'nfse.manage']);
        Schema::dropIfExists('nfse_documents');
        Schema::dropIfExists('nfse_dps_sequences');
        Schema::dropIfExists('nfse_profiles');
    }
};
