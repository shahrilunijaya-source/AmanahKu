<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add-only: the last run of each scheduled job, for the super-admin console
 * (App\Support\ScheduleHealth). A table, not a file, so cron and web can run as
 * different users and a deploy that clears the cache keeps it. Not tenant data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_job_runs', function (Blueprint $table) {
            $table->id();
            // Artisan command or closure name(); '*' marks when the feature went live.
            $table->string('name', 120)->unique();
            $table->timestamp('ran_at')->nullable();
            $table->boolean('ok')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_job_runs');
    }
};
