<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One person can now hold both kinds of opening figures in one year: a previous
     * employer's Form TP3 ('tp3') and this company's own pay before AmanahKu ('takeon').
     * Existing rows get their kind by the rule the code used until now (a named previous
     * employer = TP3, otherwise take-on). No amount is touched.
     */
    public function up(): void
    {
        Schema::table('payroll_opening_figures', function (Blueprint $table) {
            $table->string('kind', 10)->default('takeon')->after('year');
        });

        DB::table('payroll_opening_figures')->whereRaw("trim(coalesce(previous_employer, '')) <> ''")->update(['kind' => 'tp3']);

        // The new unique goes in before the old one comes out: MySQL's tenant_id foreign key
        // leans on whichever index starts with tenant_id.
        Schema::table('payroll_opening_figures', function (Blueprint $table) {
            $table->unique(['tenant_id', 'employee_id', 'year', 'kind']);
        });
        Schema::table('payroll_opening_figures', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'employee_id', 'year']);
        });
    }

    /**
     * Refuses while anyone has both kinds in one year: the old one-row unique cannot hold
     * them, and picking which row to delete is a decision for HR, not for a rollback.
     */
    public function down(): void
    {
        $both = DB::table('payroll_opening_figures')->select('tenant_id', 'employee_id', 'year')
            ->groupBy('tenant_id', 'employee_id', 'year')->havingRaw('count(*) > 1')->get();
        if ($both->isNotEmpty()) {
            throw new RuntimeException($both->count().' tenant/employee/year have both a TP3 and a take-on row ('
                .$both->map(fn ($r) => "tenant {$r->tenant_id} employee {$r->employee_id} {$r->year}")->implode(', ')
                .'). Leave this migration in place (the old code runs with it), or have HR merge or remove one row of each first.');
        }

        Schema::table('payroll_opening_figures', function (Blueprint $table) {
            $table->unique(['tenant_id', 'employee_id', 'year']);
        });
        Schema::table('payroll_opening_figures', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'employee_id', 'year', 'kind']);
            $table->dropColumn('kind');
        });
    }
};
