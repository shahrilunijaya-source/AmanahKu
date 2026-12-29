<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * HR's note per person per pull source from the Process Payroll preview:
     * {source: {employee_id: text}}. Add-only and nullable; existing runs keep null.
     */
    public function up(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->json('pull_remarks')->nullable()->after('pull_options');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_runs', function (Blueprint $table) {
            $table->dropColumn('pull_remarks');
        });
    }
};
