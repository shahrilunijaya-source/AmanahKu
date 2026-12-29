<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The RM per km a mileage claim was priced at, now that each company sets its own rates.
 * Add-only and nullable: existing rows are never touched, and an empty value means the
 * old fixed rates (Claim::MILEAGE_RATES, 0.60 car / 0.30 motorcycle).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->decimal('mileage_rate', 6, 2)->nullable()->after('distance_km');
        });
    }

    public function down(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->dropColumn('mileage_rate');
        });
    }
};
