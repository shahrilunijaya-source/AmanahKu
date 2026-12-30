<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who in HR last corrected or cancelled an approved claim, when and why, so the claim's
 * timeline can name them. Add-only and nullable: existing rows are never touched. The full
 * history (old and new amount and date) is in the audit log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->unsignedBigInteger('hr_changed_by_id')->nullable();
            $table->timestamp('hr_changed_at')->nullable();
            $table->string('hr_change_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->dropColumn(['hr_changed_by_id', 'hr_changed_at', 'hr_change_reason']);
        });
    }
};
