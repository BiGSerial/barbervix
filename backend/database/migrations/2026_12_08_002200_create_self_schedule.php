<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 1.19: origem dos bloqueios, horário extra e pedidos de folga. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_blocks', function (Blueprint $table) {
            $table->string('source', 16)->default('staff');
        });
        DB::statement("ALTER TABLE time_blocks ADD CONSTRAINT time_blocks_source_check CHECK (source IN ('staff', 'self', 'close_day', 'time_off'))");

        Schema::create('extra_hours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['professional_id', 'starts_at']);
        });
        DB::statement('ALTER TABLE extra_hours ADD CONSTRAINT extra_hours_period_check CHECK (ends_at > starts_at)');
        // H9: dois horários extras do mesmo profissional nunca se sobrepõem.
        DB::statement('ALTER TABLE extra_hours ADD CONSTRAINT extra_hours_no_overlap EXCLUDE USING gist (professional_id WITH =, tstzrange(starts_at, ends_at) WITH &&)');

        Schema::create('time_off_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('professional_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->text('note')->nullable(); // cifrada: pode trazer motivo de saúde
            $table->string('status', 16)->default('pending');
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->foreignUuid('time_block_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
            $table->index(['professional_id', 'start_date']);
        });
        DB::statement("ALTER TABLE time_off_requests ADD CONSTRAINT time_off_requests_check CHECK (end_date >= start_date AND kind IN ('day_off', 'vacation') AND status IN ('pending', 'approved', 'rejected', 'cancelled'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('time_off_requests');
        Schema::dropIfExists('extra_hours');
        DB::statement('ALTER TABLE time_blocks DROP CONSTRAINT IF EXISTS time_blocks_source_check');
        Schema::table('time_blocks', fn (Blueprint $table) => $table->dropColumn('source'));
    }
};
