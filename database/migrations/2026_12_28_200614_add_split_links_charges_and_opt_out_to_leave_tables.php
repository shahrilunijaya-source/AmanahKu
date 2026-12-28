<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * New columns only, nothing existing written:
 * - part_of_id: an approval that splits one request into paid and unpaid stretches keeps
 *   the request as the first stretch and links every later stretch to it, so screens can
 *   show one request while payroll and reports still read each row as before.
 * - charged: what the approval took, as [leave_type_id, year, days] entries, so a cancel
 *   hands back exactly that. Null on rows approved before this release (the old code
 *   took everything from the single balance row, now that person's 2026 row).
 * - leave_balances.opted_out: HR unticked the type for this person and year on Leave
 *   Setup. The row stays (its history and any charge with it) and stops the year being
 *   opened again from the rules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->foreignId('part_of_id')->nullable()->after('employee_id')
                ->constrained('leave_requests')->nullOnDelete();
            $table->json('charged')->nullable()->after('days');
        });
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->boolean('opted_out')->default(false)->after('carried_forward');
        });
    }

    public function down(): void
    {
        // Same refusal as 2026_12_28_190653's down(), checked here first: a rollback that
        // reaches that migration must stop before this one has changed anything.
        if (DB::table('leave_balances')->whereNotNull('year')->where('year', '!=', 2026)->exists()) {
            throw new RuntimeException('leave_balances holds years other than 2026; restore the pre-migration dump instead of rolling back.');
        }

        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropColumn('opted_out');
        });
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('part_of_id');
            $table->dropColumn('charged');
        });
    }
};
