<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 1.19b: foto de perfil da conta e onde ela aparece. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('photo_path')->nullable();
            $table->timestampTz('photo_updated_at')->nullable();
            $table->string('photo_visibility', 16)->default('team');
            $table->timestampTz('photo_visibility_at')->nullable();
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_photo_visibility_check CHECK (photo_visibility IN ('team', 'team_and_tv'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_photo_visibility_check');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['photo_path', 'photo_updated_at', 'photo_visibility', 'photo_visibility_at']));
    }
};
