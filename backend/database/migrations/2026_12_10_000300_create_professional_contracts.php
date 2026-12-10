<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vínculos dos profissionais por vigência (1.24c). Histórico: vínculo não é editado no passado; um
 * novo substitui o anterior a partir de uma data. Sem sobreposição por profissional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('professional_contracts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('fiscal_entity_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('kind', 20); // employee, partner, chair_renter, service_provider, owner_partner, pending
            $table->date('starts_on');
            $table->date('ends_on')->nullable(); // inclusive
            $table->string('reference', 80)->nullable(); // número/identificação do contrato
            $table->date('signed_on')->nullable();
            $table->date('union_registered_on')->nullable(); // homologação da parceria (Lei 13.352/2016, art. 1º-A §8º)
            $table->bigInteger('salary_cents')->nullable(); // empregado: salário contratual informado
            $table->bigInteger('chair_rent_cents')->nullable(); // locatário: aluguel informado
            $table->string('chair_rent_period', 8)->nullable(); // month, week, day
            $table->string('notes', 300)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('end_reason', 200)->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'professional_id', 'starts_on']);
        });
        DB::statement("ALTER TABLE professional_contracts ADD CONSTRAINT professional_contracts_kind CHECK (kind IN ('employee','partner','chair_renter','service_provider','owner_partner','pending'))");
        DB::statement('ALTER TABLE professional_contracts ADD CONSTRAINT professional_contracts_dates CHECK (ends_on IS NULL OR ends_on >= starts_on)');
        DB::statement('ALTER TABLE professional_contracts ADD CONSTRAINT professional_contracts_no_overlap EXCLUDE USING gist (professional_id WITH =, daterange(starts_on, ends_on, \'[]\') WITH &&)');

        Schema::table('commission_entries', function (Blueprint $table) {
            $table->string('contract_kind', 20)->nullable(); // snapshot do vínculo no dia do atendimento
            $table->boolean('contract_regular')->nullable(); // parceria com homologação informada
        });
        RoleGrants::grant(['owner' => ['contracts.manage'], 'manager' => ['contracts.manage']]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['contracts.manage']);
        Schema::table('commission_entries', fn (Blueprint $table) => $table->dropColumn(['contract_kind', 'contract_regular']));
        Schema::dropIfExists('professional_contracts');
    }
};
