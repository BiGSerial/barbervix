<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 1.18b: prazo do check-in, quando vale a prioridade e a prioridade de cada passagem. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            $table->smallInteger('checkin_deadline_min')->default(-15);
            $table->string('appointment_priority', 20)->default('from_check_in');
        });
        DB::statement('ALTER TABLE units ADD CONSTRAINT units_checkin_deadline_check CHECK (checkin_deadline_min BETWEEN -60 AND 30)');
        DB::statement("ALTER TABLE units ADD CONSTRAINT units_appointment_priority_check CHECK (appointment_priority IN ('from_check_in', 'from_start'))");

        Schema::table('visits', function (Blueprint $table) {
            $table->timestampTz('priority_at')->nullable();
        });
        // Passagens já existentes de agendamento mantêm a prioridade do horário marcado (regra anterior).
        DB::statement('UPDATE visits SET priority_at = appointments.starts_at FROM appointments WHERE appointments.id = visits.appointment_id');
    }

    public function down(): void
    {
        Schema::table('visits', fn (Blueprint $table) => $table->dropColumn('priority_at'));
        DB::statement('ALTER TABLE units DROP CONSTRAINT IF EXISTS units_checkin_deadline_check');
        DB::statement('ALTER TABLE units DROP CONSTRAINT IF EXISTS units_appointment_priority_check');
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn(['checkin_deadline_min', 'appointment_priority']));
    }
};
