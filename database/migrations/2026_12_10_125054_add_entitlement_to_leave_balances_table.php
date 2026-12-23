<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's own yearly entitlement for a leave type, when it differs from the type's
 * default (pro-rated joiners, longer service, senior staff). NULL means "follow the
 * leave type's entitlement", so every existing row keeps showing exactly what it did
 * and a later change to the type's default still reaches everyone not overridden.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->decimal('entitlement', 5, 1)->nullable()->after('balance');
        });
    }

    public function down(): void
    {
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropColumn('entitlement');
        });
    }
};
