<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add-only: HR's "no other pay this year" mark per person per year, so the PCB reminder
     * stops listing them. A new table, not a zero PayrollOpeningFigure row, so PCB, EA form,
     * CP8D, take-on import and TP3 checks never see it.
     */
    public function up(): void
    {
        Schema::create('payroll_pcb_clears', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->foreignId('cleared_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'employee_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_pcb_clears');
    }
};
