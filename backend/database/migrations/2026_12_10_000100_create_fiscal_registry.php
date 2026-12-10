<?php

use App\Support\Access\RoleGrants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Cadastro fiscal e contrapartes (1.24a, docs/etapa-1/contabil.md §1, ADR-0010).
 *
 * - fiscal_entities: o CNPJ do próprio estabelecimento (emitente, escopo do fechamento mensal).
 * - counterparties: pessoa física ou jurídica com papéis múltiplos; CPF/CNPJ cifrado com índice cego.
 * - tabs.payer/tax_taker: pagador e tomador fiscal distintos do cliente atendido.
 *
 * Backfill: cada cliente e cada profissional ganha uma contraparte só com o nome que já existe.
 * Nenhum documento, endereço ou contato é deduzido (dados desconhecidos continuam desconhecidos).
 */
return new class extends Migration
{
    private const ADDRESS = ['street' => 120, 'number' => 10, 'complement' => 60, 'district' => 60, 'city' => 60, 'state' => 2, 'postal_code' => 8, 'city_ibge' => 7];

    public function up(): void
    {
        Schema::create('fiscal_entities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('legal_name', 120);
            $table->string('trade_name', 80)->nullable();
            $table->string('cnpj', 14); // CNPJ do estabelecimento: dado público de registro, texto (alfanumérico)
            $table->string('tax_regime', 20)->default('unknown');
            $table->string('municipal_registration', 20)->nullable();
            $table->string('state_registration', 20)->nullable();
            foreach (self::ADDRESS as $col => $len) {
                $table->string($col, $len)->nullable();
            }
            $table->string('status', 10)->default('active');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['organization_id', 'cnpj']);
        });
        DB::statement("ALTER TABLE fiscal_entities ADD CONSTRAINT fiscal_entities_check CHECK (
            cnpj ~ '^[0-9A-Z]{12}[0-9]{2}$' AND status IN ('active', 'inactive')
            AND tax_regime IN ('unknown', 'mei', 'simples_nacional', 'lucro_presumido', 'lucro_real')
            AND (city_ibge IS NULL OR city_ibge ~ '^[0-9]{7}$') AND (postal_code IS NULL OR postal_code ~ '^[0-9]{8}$'))");

        Schema::table('units', fn (Blueprint $table) => $table->foreignUuid('fiscal_entity_id')->nullable()->constrained()->restrictOnDelete());

        Schema::create('counterparties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('kind', 10); // person | company
            $table->string('name', 120); // nome completo ou razão social
            $table->string('trade_name', 80)->nullable();
            $table->string('tax_id_type', 4)->nullable();
            $table->text('tax_id')->nullable(); // cifrado
            $table->char('tax_id_hash', 64)->nullable(); // índice cego por organização e tipo
            $table->string('tax_id_hint', 20)->nullable(); // máscara para listas
            $table->string('municipal_registration', 20)->nullable();
            $table->string('state_registration', 20)->nullable();
            foreach (self::ADDRESS as $col => $len) {
                $table->string($col, $len)->nullable();
            }
            $table->text('email')->nullable();
            $table->char('email_hash', 64)->nullable();
            $table->text('phone')->nullable();
            $table->char('phone_hash', 64)->nullable();
            $table->jsonb('roles')->default('[]');
            $table->foreignUuid('client_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('notes', 300)->nullable();
            $table->string('status', 10)->default('active');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE counterparties ADD CONSTRAINT counterparties_check CHECK (
            kind IN ('person', 'company') AND status IN ('active', 'inactive')
            AND ((tax_id IS NULL) = (tax_id_hash IS NULL) AND (tax_id IS NULL) = (tax_id_type IS NULL))
            AND (tax_id_type IS NULL OR (kind = 'person' AND tax_id_type = 'cpf') OR (kind = 'company' AND tax_id_type = 'cnpj'))
            AND jsonb_typeof(roles) = 'array'
            AND (city_ibge IS NULL OR city_ibge ~ '^[0-9]{7}$') AND (postal_code IS NULL OR postal_code ~ '^[0-9]{8}$'))");
        // Duplicidade de documento barrada no banco (contabil.md §1).
        DB::statement('CREATE UNIQUE INDEX counterparties_tax_id_unique ON counterparties (organization_id, tax_id_hash) WHERE tax_id_hash IS NOT NULL');
        DB::statement('CREATE INDEX counterparties_roles ON counterparties USING gin (roles)');
        DB::statement('CREATE INDEX counterparties_name ON counterparties (organization_id, lower(name))');

        Schema::table('tabs', function (Blueprint $table) {
            $table->foreignUuid('payer_counterparty_id')->nullable()->constrained('counterparties')->restrictOnDelete();
            $table->foreignUuid('tax_taker_counterparty_id')->nullable()->constrained('counterparties')->restrictOnDelete();
        });

        $now = now();
        foreach (DB::table('clients')->orderBy('id')->cursor() as $client) {
            DB::table('counterparties')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $client->organization_id, 'kind' => 'person', 'name' => mb_substr((string) $client->name, 0, 120),
                'roles' => json_encode(['client']), 'client_id' => $client->id, 'status' => $client->status === 'active' ? 'active' : 'inactive',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $professionals = DB::table('professionals')->leftJoin('memberships', 'memberships.id', '=', 'professionals.membership_id')
            ->leftJoin('users', 'users.id', '=', 'memberships.user_id')
            ->select('professionals.id', 'professionals.organization_id', 'professionals.display_name', 'professionals.status', 'users.name as user_name')->orderBy('professionals.id')->get();
        foreach ($professionals as $p) {
            DB::table('counterparties')->insert([
                'id' => (string) Str::uuid7(), 'organization_id' => $p->organization_id, 'kind' => 'person',
                'name' => mb_substr((string) ($p->user_name ?? $p->display_name), 0, 120), 'roles' => json_encode(['professional']),
                'professional_id' => $p->id, 'status' => $p->status === 'active' ? 'active' : 'inactive', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        RoleGrants::grant([
            'owner' => ['counterparties.view', 'counterparties.manage', 'fiscal.document.view_full', 'fiscal.manage'],
            'manager' => ['counterparties.view', 'counterparties.manage', 'fiscal.document.view_full'],
            'cashier' => ['counterparties.view', 'counterparties.manage'],
        ]);
    }

    public function down(): void
    {
        RoleGrants::revoke(['counterparties.view', 'counterparties.manage', 'fiscal.document.view_full', 'fiscal.manage']);
        Schema::table('tabs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payer_counterparty_id');
            $table->dropConstrainedForeignId('tax_taker_counterparty_id');
        });
        Schema::dropIfExists('counterparties');
        Schema::table('units', fn (Blueprint $table) => $table->dropConstrainedForeignId('fiscal_entity_id'));
        Schema::dropIfExists('fiscal_entities');
    }
};
