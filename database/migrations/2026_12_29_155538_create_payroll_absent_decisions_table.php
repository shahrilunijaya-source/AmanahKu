<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add-only: HR's decision per day without clock in, Unpaid or Paid (with a remark), saved
     * as HR goes so the wizard can be left and resumed. Not attendance, not leave: no existing
     * row is touched, and payslips keep their own absent_dates.
     */
    public function up(): void
    {
        Schema::create('payroll_absent_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('decision', 10);
            $table->string('remark', 200)->nullable();
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'employee_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_absent_decisions');
    }
};
