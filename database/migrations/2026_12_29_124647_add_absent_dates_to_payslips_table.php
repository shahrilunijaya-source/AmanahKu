<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Add-only: the no-clock-in days HR confirmed to cut on this payslip (Y-m-d list). Existing rows stay null. */
    public function up(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->json('absent_dates')->nullable()->after('pulled_unpaid_days');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropColumn('absent_dates');
        });
    }
};
