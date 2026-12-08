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
            $table->smallInteger('late_tolerance_min')->default(15);
        });
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_late_tolerance_check CHECK (late_tolerance_min BETWEEN 0 AND 60)');

        DB::statement('ALTER TABLE appointments DROP CONSTRAINT appointments_check');
        DB::statement("ALTER TABLE appointments ADD CONSTRAINT appointments_check CHECK (ends_at > starts_at AND blocked_until >= ends_at AND estimated_total_cents >= 0 AND status IN ('scheduled', 'cancelled', 'no_show', 'completed') AND (cancel_reason IS NULL OR cancel_reason IN ('client_request', 'shop', 'other')))");
        // Atendido continua ocupando o horário (a exclusão vale para agendado e atendido).
        DB::statement('ALTER TABLE appointments DROP CONSTRAINT appointments_no_double_booking');
        DB::statement("ALTER TABLE appointments ADD CONSTRAINT appointments_no_double_booking EXCLUDE USING gist (professional_id WITH =, tstzrange(starts_at, blocked_until) WITH &&) WHERE (status IN ('scheduled', 'completed'))");

        Schema::create('visits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('appointment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignUuid('client_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('walk_in_name', 40)->nullable();
            $table->jsonb('service_ids')->nullable();
            $table->foreignUuid('preferred_professional_id')->nullable()->constrained('professionals')->restrictOnDelete();
            $table->foreignUuid('professional_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('station_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('waiting');
            $table->string('check_in_method', 16);
            $table->boolean('late')->default(false);
            $table->timestampTz('checked_in_at');
            $table->timestampTz('called_at')->nullable();
            $table->smallInteger('call_count')->default(0);
            $table->uuid('call_request_id')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['unit_id', 'status', 'checked_in_at']);
            $table->index(['professional_id', 'status']);
        });
        DB::statement("ALTER TABLE visits ADD CONSTRAINT visits_check CHECK (status IN ('waiting', 'called', 'in_service', 'done', 'missed', 'left') AND check_in_method IN ('reception', 'link', 'walk_in') AND call_count BETWEEN 0 AND 3 AND (appointment_id IS NOT NULL OR client_id IS NOT NULL OR walk_in_name IS NOT NULL))");
        // Um profissional atende uma pessoa por vez (chamado ou em atendimento).
        DB::statement("CREATE UNIQUE INDEX visits_one_active_per_professional ON visits (professional_id) WHERE status IN ('called', 'in_service')");

        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('visits');
        DB::statement('ALTER TABLE units DROP CONSTRAINT IF EXISTS units_late_tolerance_check');
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn('late_tolerance_min'));
    }
};
