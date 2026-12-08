<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->smallInteger('slot_interval_min')->default(15);
        });
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_slot_interval_check CHECK (slot_interval_min IN (5, 10, 15, 20, 30, 60))');

        Schema::create('clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            // Dados de contato cifrados; localizados só pelo índice cego (HMAC).
            $table->text('phone')->nullable();
            $table->char('phone_hash', 64)->nullable();
            $table->text('email')->nullable();
            $table->char('email_hash', 64)->nullable();
            $table->string('status', 16)->default('active');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['organization_id', 'phone_hash']);
            $table->unique(['organization_id', 'email_hash']);
        });
        DB::statement('CREATE INDEX clients_org_name_idx ON clients (organization_id, lower(name))');

        Schema::create('appointments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('client_id')->constrained()->restrictOnDelete();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            // Fim + intervalo de limpeza: é o que ocupa o profissional.
            $table->timestampTz('blocked_until');
            $table->string('status', 16)->default('scheduled');
            $table->bigInteger('estimated_total_cents');
            $table->string('note', 200)->nullable();
            $table->string('cancel_reason', 16)->nullable();
            $table->string('cancel_note', 200)->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'unit_id', 'starts_at']);
            $table->index(['professional_id', 'starts_at']);
            $table->index(['client_id', 'starts_at']);
        });
        DB::statement("ALTER TABLE appointments ADD CONSTRAINT appointments_check CHECK (ends_at > starts_at AND blocked_until >= ends_at AND estimated_total_cents >= 0 AND status IN ('scheduled', 'cancelled') AND (cancel_reason IS NULL OR cancel_reason IN ('client_request', 'shop', 'other')))");
        // Barreira final contra dupla reserva: um profissional, um cliente por vez (em qualquer unidade).
        DB::statement("ALTER TABLE appointments ADD CONSTRAINT appointments_no_double_booking EXCLUDE USING gist (professional_id WITH =, tstzrange(starts_at, blocked_until) WITH &&) WHERE (status = 'scheduled')");

        Schema::create('appointment_services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('appointment_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('service_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->bigInteger('price_cents');
            $table->smallInteger('duration_min');
            $table->smallInteger('buffer_min');
            $table->smallInteger('position');
        });
        DB::statement('ALTER TABLE appointment_services ADD CONSTRAINT appointment_services_check CHECK (price_cents >= 0 AND duration_min > 0 AND buffer_min >= 0)');

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_services');
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('clients');
        DB::statement('ALTER TABLE units DROP CONSTRAINT IF EXISTS units_slot_interval_check');
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn('slot_interval_min'));
    }
};
