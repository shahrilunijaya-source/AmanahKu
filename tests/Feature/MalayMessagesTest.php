<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Support\StaffImportText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * With the screen in BM (the amanahku-lang cookie), the results and refusals of leave,
 * claims, joined dates, staff import and leave settings read in Malay, and in English
 * without it.
 */
class MalayMessagesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
    }

    private function member(string $role, string $name, ?int $reportsToId = null): Employee
    {
        $this->seq++;
        $user = User::create(['name' => $name, 'email' => "user{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => $name, 'status' => 'active',
            'workload' => 'green', 'reports_to_id' => $reportsToId, 'joined_at' => '2020-01-01']);
    }

    private function as(Employee $e, string $lang = 'ms'): self
    {
        $this->actingAs($e->user)->withSession(['current_tenant' => $this->tenant->id])->withUnencryptedCookie('amanahku-lang', $lang);

        return $this;
    }

    public function test_leave_results_and_refusals_read_in_malay(): void
    {
        $annual = LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => 'Annual Leave', 'entitlement' => 16]);
        $staff = $this->member('employee', 'Aina');
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $annual->id, 'balance' => 16]);
        $leave = $staff->leaveRequests()->create(['tenant_id' => $this->tenant->id, 'leave_type_id' => $annual->id, 'status' => 'submitted',
            'days' => 1, 'date_from' => now()->addDays(20)->toDateString(), 'date_to' => now()->addDays(20)->toDateString()]);

        $this->as($staff)->post('/app/leave', ['leave_type_id' => $annual->id, 'date_from' => now()->addDays(30)->toDateString(),
            'date_to' => now()->addDays(31)->toDateString(), 'half_day_period' => 'am', 'reason' => 'Urusan keluarga'])
            ->assertSessionHasErrors(['half_day_period' => 'Cuti separuh hari mesti bermula dan berakhir pada hari yang sama.']);
        $this->as($staff)->post('/app/leave', ['leave_type_id' => $annual->id, 'date_from' => now()->addDays(30)->toDateString(), 'date_to' => now()->addDays(30)->toDateString()])
            ->assertSessionHasErrors(['reason' => 'Nyatakan sebab anda perlukan cuti ini — pengurus anda akan membacanya.']);

        $this->as($staff)->post(route('leave.cancel', $leave))->assertSessionHas('ok', 'Permohonan cuti dibatalkan.');

        $again = $staff->leaveRequests()->create(['tenant_id' => $this->tenant->id, 'leave_type_id' => $annual->id, 'status' => 'submitted',
            'days' => 1, 'date_from' => now()->addDays(22)->toDateString(), 'date_to' => now()->addDays(22)->toDateString()]);
        $this->as($staff, 'en')->post(route('leave.cancel', $again))->assertSessionHas('ok', 'Leave application cancelled.');
    }

    public function test_leave_settings_results_read_in_malay(): void
    {
        $hr = $this->member('hr', 'Hidayah');

        $this->as($hr)->post('/app/leave-setup/types', ['name' => 'Study', 'entitlement' => 3])
            ->assertSessionHas('ok', 'Jenis cuti Study ditambah.');
        $this->as($hr)->post('/app/leave-setup/holidays', ['name' => 'Hari Keluarga', 'date' => now()->addMonth()->toDateString()])
            ->assertSessionHas('ok', 'Hari Keluarga ditambah.');
    }

    public function test_claim_results_read_in_malay(): void
    {
        $staff = $this->member('employee', 'Aina');
        $claim = Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $staff->id, 'type' => 'travel', 'amount' => 40,
            'date' => now()->toDateString(), 'status' => 'submitted', 'title' => 'Parking']);

        $this->as($staff)->post("/app/claims/{$claim->id}/cancel")->assertSessionHas('ok', 'Tuntutan dibatalkan.');
    }

    public function test_joined_dates_and_staff_import_read_in_malay(): void
    {
        $hr = $this->member('hr', 'Hidayah');

        $this->as($hr)->post('/app/employees/joined-dates/apply', ['token' => 'stale'])
            ->assertSessionHas('error', 'Pratonton itu sudah tamat tempoh. Muat naik fail sekali lagi.');

        $csv = "name,email,joined\nAli bin Ahmad,ali@example.com,2022-03-14\nNo Mail,not-an-email,2022-03-14\n";
        $this->as($hr)->post('/app/employees/import', ['file' => UploadedFile::fake()->createWithContent('staff.csv', $csv)])
            ->assertSessionHas('error', '1 staf diimport. 1 baris dilangkau: Baris 3: E-mel tidak sah.');

        $this->assertSame('Bank "XYZ" tidak dikenali, jadi bank perlu dipilih pada profil mereka untuk gaji.',
            StaffImportText::ms('Bank "XYZ" not recognised, so payroll still needs it picked on their profile.'));
        $this->assertSame('Ali masih bekerja di sini. Rekodkan peletakan jawatan pada profil mereka.',
            StaffImportText::ms('Ali still works here. Record their resignation on their profile instead.'));
        $this->assertSame('Something new.', StaffImportText::ms('Something new.'), 'An unknown line stays as it is.');
    }
}
