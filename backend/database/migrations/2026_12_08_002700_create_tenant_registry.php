<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ADR-0008/0009 (fase S1): registro do banco de cada barbearia, endereço e credenciais cifradas. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('subdomain', 40)->nullable()->unique();
            // shared: no banco único (modo atual); provisioning → ready | failed; suspended; closing; closed
            $table->string('db_status', 12)->default('shared');
            $table->string('database_name', 63)->nullable()->unique();
            $table->timestampTz('provisioned_at')->nullable();
            $table->string('provision_error', 200)->nullable();
        });
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_db_status_check CHECK (db_status IN ('shared','provisioning','ready','failed','suspended','closing','closed'))");
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT organizations_subdomain_check CHECK (subdomain IS NULL OR subdomain ~ '^[a-z0-9]([a-z0-9-]{1,38})[a-z0-9]$')");

        Schema::create('tenant_credentials', function (Blueprint $table) {
            $table->foreignUuid('organization_id')->primary()->constrained()->restrictOnDelete();
            $table->string('username', 63);
            $table->text('secret'); // senha cifrada com TENANT_CREDENTIALS_KEY
            $table->timestampTz('rotated_at');
            $table->timestampsTz();
        });

        Schema::create('reserved_subdomains', function (Blueprint $table) {
            $table->string('subdomain', 40)->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->timestampTz('until'); // endereço antigo redireciona até aqui (90 dias)
        });

        // Endereço inicial das barbearias que já existem: o slug, se for válido.
        foreach (DB::table('organizations')->get(['id', 'slug']) as $org) {
            if (preg_match('/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/', (string) $org->slug)) {
                DB::table('organizations')->where('id', $org->id)->update(['subdomain' => $org->slug]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reserved_subdomains');
        Schema::dropIfExists('tenant_credentials');
        Schema::table('organizations', fn (Blueprint $t) => $t->dropColumn(['subdomain', 'db_status', 'database_name', 'provisioned_at', 'provision_error']));
    }
};
