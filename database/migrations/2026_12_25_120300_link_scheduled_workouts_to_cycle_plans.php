<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editing a weekly cycle plan generated its sessions again without removing
 * the ones it had made before, so every edit doubled them. Sessions now
 * remember the plan that made them, and an edit replaces exactly those.
 * Sessions from before this column have no plan and are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_workouts', function (Blueprint $table) {
            $table->foreignId('weekly_cycle_plan_id')
                ->nullable()
                ->after('workout_id')
                ->constrained()
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_workouts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('weekly_cycle_plan_id');
        });
    }
};
