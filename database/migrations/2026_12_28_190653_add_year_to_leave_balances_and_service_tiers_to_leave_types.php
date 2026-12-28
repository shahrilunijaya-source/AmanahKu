<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Leave is charged to the calendar year each day falls in, so a balance becomes one row
 * per person, type and year instead of one running row per person and type.
 *
 * Existing rows are the balances the app has kept since it went live in 2026 (no year
 * rollover has ever reset Annual or Medical), so they are stamped 2026. No balance or
 * entitlement value is changed. HR-granted quota (Replacement) is not a yearly
 * entitlement and keeps one row with no year.
 *
 * leave_types.service_tiers holds the length-of-service rule HR sets on Leave Setup,
 * e.g. [{"years":0,"days":15},{"years":5,"days":18}]. NULL keeps the flat entitlement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->nullable()->after('leave_type_id');
            // Days brought in from the previous year on 1 January. NULL = not rolled over yet.
            $table->decimal('carried_forward', 5, 1)->nullable()->after('entitlement');
        });

        $grantedTypeIds = DB::table('leave_types')->where('is_hr_granted_only', true)->pluck('id');
        DB::table('leave_balances')->whereNotIn('leave_type_id', $grantedTypeIds)->update(['year' => 2026]);

        // The new unique index is added first: it also starts with employee_id, so the
        // employee foreign key keeps an index to use when the old one is dropped (MySQL).
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unique(['employee_id', 'leave_type_id', 'year']);
        });
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropUnique(['employee_id', 'leave_type_id']);
        });

        Schema::table('leave_types', function (Blueprint $table) {
            $table->json('service_tiers')->nullable()->after('entitlement');
        });
    }

    public function down(): void
    {
        // Only the 2026 (or yearless) rows fit back under the old one-row-per-type index.
        // Later years are real balances, so refuse rather than delete them. Checked before
        // any change: MySQL cannot undo DDL, so a refusal must leave everything in place.
        if (DB::table('leave_balances')->whereNotNull('year')->where('year', '!=', 2026)->exists()) {
            throw new RuntimeException('leave_balances holds years other than 2026; restore the pre-migration dump instead of rolling back.');
        }

        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropColumn('service_tiers');
        });

        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unique(['employee_id', 'leave_type_id']);
        });
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropUnique(['employee_id', 'leave_type_id', 'year']);
            $table->dropColumn(['year', 'carried_forward']);
        });
    }
};
