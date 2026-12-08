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
        Schema::create('services', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 80);
            $table->string('description', 300)->nullable();
            $table->smallInteger('duration_min');
            $table->smallInteger('buffer_min')->default(0);
            $table->bigInteger('price_cents');
            $table->string('status', 16)->default('active');
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX services_org_name_unique ON services (organization_id, lower(name))');
        DB::statement('ALTER TABLE services ADD CONSTRAINT services_values_check CHECK (duration_min BETWEEN 5 AND 480 AND duration_min % 5 = 0 AND buffer_min BETWEEN 0 AND 60 AND price_cents >= 0)');

        Schema::create('service_unit', function (Blueprint $table) {
            $table->foreignUuid('service_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            // Preço próprio da unidade; nulo = preço do catálogo.
            $table->bigInteger('price_cents')->nullable();
            $table->primary(['service_id', 'unit_id']);
        });
        DB::statement('ALTER TABLE service_unit ADD CONSTRAINT service_unit_price_check CHECK (price_cents IS NULL OR price_cents >= 0)');

        Schema::create('professionals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('membership_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('display_name', 60);
            $table->string('status', 16)->default('active');
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX professionals_org_name_unique ON professionals (organization_id, lower(display_name))');

        Schema::create('professional_unit', function (Blueprint $table) {
            $table->foreignUuid('professional_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->primary(['professional_id', 'unit_id']);
        });

        Schema::create('professional_service', function (Blueprint $table) {
            $table->foreignUuid('professional_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('service_id')->constrained()->cascadeOnDelete();
            // Duração própria do profissional; nulo = duração do serviço.
            $table->smallInteger('duration_min')->nullable();
            $table->primary(['professional_id', 'service_id']);
        });
        DB::statement('ALTER TABLE professional_service ADD CONSTRAINT professional_service_duration_check CHECK (duration_min IS NULL OR (duration_min BETWEEN 5 AND 480 AND duration_min % 5 = 0))');

        Schema::create('stations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->string('name', 40);
            $table->string('sector', 40)->nullable();
            $table->string('status', 16)->default('active');
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX stations_unit_name_unique ON stations (unit_id, lower(name))');

        Schema::create('unit_hours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('weekday');
            $table->smallInteger('start_min');
            $table->smallInteger('end_min');
            $table->index(['unit_id', 'weekday']);
        });
        DB::statement('ALTER TABLE unit_hours ADD CONSTRAINT unit_hours_check CHECK (weekday BETWEEN 0 AND 6 AND start_min >= 0 AND end_min <= 1440 AND start_min < end_min)');
        DB::statement('ALTER TABLE unit_hours ADD CONSTRAINT unit_hours_no_overlap EXCLUDE USING gist (unit_id WITH =, weekday WITH =, int4range(start_min, end_min) WITH &&)');

        Schema::create('work_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('weekday');
            $table->string('kind', 8); // work | break
            $table->smallInteger('start_min');
            $table->smallInteger('end_min');
            $table->index(['professional_id', 'unit_id', 'weekday']);
        });
        DB::statement("ALTER TABLE work_schedules ADD CONSTRAINT work_schedules_check CHECK (weekday BETWEEN 0 AND 6 AND kind IN ('work', 'break') AND start_min >= 0 AND end_min <= 1440 AND start_min < end_min)");
        // Ninguém trabalha em dois lugares ao mesmo tempo (vale entre unidades).
        DB::statement("ALTER TABLE work_schedules ADD CONSTRAINT work_schedules_no_overlap EXCLUDE USING gist (professional_id WITH =, weekday WITH =, int4range(start_min, end_min) WITH &&) WHERE (kind = 'work')");

        Schema::create('time_blocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->string('kind', 16);
            $table->foreignUuid('unit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('professional_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('station_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->boolean('all_day')->default(false);
            $table->string('note', 200)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'starts_at', 'ends_at']);
        });
        DB::statement("ALTER TABLE time_blocks ADD CONSTRAINT time_blocks_check CHECK (ends_at > starts_at AND kind IN ('day_off', 'vacation', 'absence', 'block', 'holiday') AND (unit_id IS NOT NULL OR professional_id IS NOT NULL))");

        $this->syncSystemRoles();
    }

    public function down(): void
    {
        foreach (['time_blocks', 'work_schedules', 'unit_hours', 'stations', 'professional_service', 'professional_unit', 'professionals', 'service_unit', 'services'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** Perfis padrão das organizações existentes recebem as permissões novas. */
    private function syncSystemRoles(): void
    {
        foreach (SystemRole::cases() as $role) {
            DB::table('roles')->where('is_system', true)->where('key', $role->value)->update([
                'permissions' => json_encode(array_map(fn (Permission $p) => $p->value, $role->permissions())),
            ]);
        }
    }
};
