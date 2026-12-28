<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeProgression;
use App\Models\EmploymentType;
use App\Models\Position;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmploymentRecordService;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** staff:report-profile-save-wipes lists fields a profile save cleared, and writes nothing. */
class ReportProfileSaveWipesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function staffWithEverything(): Employee
    {
        $user = User::create(['name' => 'Hr', 'email' => 'hr@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'hr']);
        Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => 'Hr', 'status' => 'active', 'workload' => 'green']);
        $dept = Department::create(['tenant_id' => $this->tenant->id, 'name' => 'Finance']);
        $band = Position::create(['tenant_id' => $this->tenant->id, 'department_id' => $dept->id, 'title' => 'Executive', 'max_salary' => 9000]);
        $branch = Branch::create(['tenant_id' => $this->tenant->id, 'name' => 'PJ HQ']);
        $type = EmploymentType::create(['tenant_id' => $this->tenant->id, 'name' => 'Permanent']);
        $boss = Employee::create(['tenant_id' => $this->tenant->id, 'name' => 'Boss Person', 'status' => 'active', 'workload' => 'green']);
        $e = Employee::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Adibah Zain', 'staff_id' => 'AC00042', 'status' => 'active', 'workload' => 'green',
            'position_id' => $band->id, 'department_id' => $dept->id, 'branch_id' => $branch->id, 'employment_type_id' => $type->id,
            'reports_to_id' => $boss->id, 'salary' => 4500,
        ]);
        app(EmploymentRecordService::class)->hire($e);
        $this->actingAs($user)->withSession(['current_tenant' => $this->tenant->id]);

        return $e;
    }

    private function wipedStaff(): Employee
    {
        $e = $this->staffWithEverything();
        // The rows the faulty profile save left (9a79249e until the fix): the same route with
        // every employment field empty, which the fixed code still treats as a clear.
        $this->post(route('employees.update', $e), ['name' => $e->name, 'staff_id' => $e->staff_id, 'status' => 'active', 'work_arrangement' => 'office',
            'position_id' => '', 'branch_id' => '', 'employment_type_id' => '', 'reports_to_id' => '', 'salary' => '']);

        return $e;
    }

    public function test_lists_each_cleared_field_with_its_last_known_value_and_writes_nothing(): void
    {
        $e = $this->wipedStaff();
        $this->assertNull($e->refresh()->branch_id, 'precondition: the save cleared the branch');

        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $writes[] = $query->sql;
            }
        });
        $counts = [EmployeeProgression::count(), Employee::count(), AuditLog::count()];

        $this->assertSame(0, Artisan::call('staff:report-profile-save-wipes', ['--tenant' => 'acme']));
        $out = Artisan::output();

        $this->assertSame([], $writes);
        $this->assertSame($counts, [EmployeeProgression::count(), Employee::count(), AuditLog::count()]);
        foreach (['department' => 'Finance', 'branch' => 'PJ HQ', 'position' => 'Executive', 'employment_type' => 'Permanent', 'reports_to' => 'Boss Person', 'basic_salary' => '(amount hidden)'] as $field => $last) {
            $this->assertMatchesRegularExpression('/AC00042 .*\| '.$field.' +\| '.preg_quote($last, '/').' .*\| yes +\| still empty/', $out, $field);
        }
        $this->assertStringContainsString('6 cleared field(s)', $out);
        $this->assertStringNotContainsString('4500', $out);
        $this->assertStringContainsString('check each value with the staff member', $out);
        $this->assertStringContainsString('add --show-salary', $out);

        Artisan::call('staff:report-profile-save-wipes', ['--show-salary' => true]);
        $this->assertMatchesRegularExpression('/AC00042 .*\\| basic_salary +\\| 4500 .*\\| yes +\\| still empty/', Artisan::output());
    }

    public function test_an_employment_tab_clear_is_listed_as_not_a_profile_save(): void
    {
        $e = $this->staffWithEverything();
        // An intentional clear on the Employment tab: an "updated" row, no "Updated employee" audit row.
        $this->post(route('employees.employment.update', $e), ['effective_on' => now()->toDateString(), 'branch_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($e->refresh()->branch_id);

        Artisan::call('staff:report-profile-save-wipes');

        $this->assertMatchesRegularExpression('/AC00042 .*\\| branch .*\\| no +\\|/', Artisan::output());
    }

    public function test_reports_nothing_when_nothing_was_cleared(): void
    {
        $this->assertSame(0, Artisan::call('staff:report-profile-save-wipes'));
        $this->assertStringContainsString('No cleared employment fields found.', Artisan::output());
        $this->assertSame(1, Artisan::call('staff:report-profile-save-wipes', ['--tenant' => 'nope']));
    }
}
