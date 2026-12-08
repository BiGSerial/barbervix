<?php

use App\Domain\Access\Permission;
use App\Domain\Access\SystemRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Contingência offline (entrega 1.9, ADR-0007). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->text('public_key');
            $table->string('status', 10)->default('active');
            $table->unsignedInteger('last_sequence')->default(0);
            $table->string('last_hash', 64)->default(str_repeat('0', 64));
            $table->foreignUuid('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_sync_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE offline_devices ADD CONSTRAINT offline_devices_status_check CHECK (status IN ('active', 'revoked', 'blocked'))");
        DB::statement("CREATE UNIQUE INDEX offline_devices_one_active ON offline_devices (unit_id) WHERE status = 'active'");

        Schema::create('offline_grants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('device_id')->constrained('offline_devices')->restrictOnDelete();
            $table->timestampTz('issued_at');
            $table->timestampTz('expires_at');
            $table->integer('skew_ms');
            $table->bigInteger('max_payment_cents');
            $table->jsonb('operators');
            $table->string('price_version', 64);
            $table->foreignUuid('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');
        });

        Schema::create('offline_pins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('membership_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('salt', 32);
            $table->string('hash', 64);
            $table->unsignedInteger('iterations');
            $table->timestampsTz();
        });

        Schema::create('offline_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('device_id')->constrained('offline_devices')->restrictOnDelete();
            $table->uuid('grant_id')->nullable();
            $table->unsignedInteger('sequence');
            $table->string('prev_hash', 64);
            $table->string('hash', 64);
            $table->text('signature');
            $table->text('body');
            $table->string('type', 20);
            $table->jsonb('payload');
            $table->uuid('operator_membership_id')->nullable();
            $table->timestampTz('device_time')->nullable();
            $table->timestampTz('estimated_at')->nullable();
            $table->timestampTz('received_at');
            $table->string('status', 10);
            $table->boolean('flagged')->default(false);
            $table->string('error_code', 60)->nullable();
            $table->string('message', 300)->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->string('resolution_note', 200)->nullable();
            $table->unique(['device_id', 'sequence']);
            $table->index(['unit_id', 'resolved_at']);
        });
        DB::statement("ALTER TABLE offline_events ADD CONSTRAINT offline_events_status_check CHECK (status IN ('applied', 'rejected'))");

        // Auditoria é só inserção; a coluna nova não muda isso.
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->uuid('offline_event_id')->nullable();
        });

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('audit_logs', fn (Blueprint $t) => $t->dropColumn('offline_event_id'));
        Schema::dropIfExists('offline_events');
        Schema::dropIfExists('offline_pins');
        Schema::dropIfExists('offline_grants');
        Schema::dropIfExists('offline_devices');
    }
};
