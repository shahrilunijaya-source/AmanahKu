<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropColumn('opted_out');
        });
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('part_of_id');
            $table->dropColumn('charged');
        });
    }
};
