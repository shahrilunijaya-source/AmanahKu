<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\Employee;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * My claims: the month and status filter over the list, and the claim form link following the month.
 */
class MyClaimsMonthFilterTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Employee $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-29 10:00:00', 'Asia/Kuala_Lumpur'));
        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $user = User::create(['name' => 'Shazwan', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => 'employee']);
        $this->staff = Employee::create(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => 'Shazwan', 'status' => 'active',
            'workload' => 'green', 'date_of_birth' => '1990-01-01', 'joined_at' => '2020-01-01', 'salary' => 4000]);
    }

    private function claim(string $date, string $status, float $amount): void
    {
        Claim::create(['tenant_id' => $this->tenant->id, 'employee_id' => $this->staff->id, 'type' => 'expense',
            'title' => "Claim {$date}", 'amount' => $amount, 'status' => $status, 'date' => $date]);
    }

    private function page(): string
    {
        return $this->actingAs($this->staff->user)->withSession(['current_tenant' => $this->tenant->id])
            ->get('/app/claims')->assertOk()->getContent();
    }

    public function test_month_list_holds_only_the_persons_claim_months_newest_first_by_claim_date(): void
    {
        $this->claim('2026-09-14', 'paid', 30);
        $this->claim('2026-11-03', 'submitted', 50);
        $this->claim('2026-11-20', 'rejected', 20);

        $html = $this->page();

        preg_match('/<select id="mine-month".*?<\/select>/s', $html, $select);
        preg_match_all('/<option value="([^"]*)"/', $select[0], $values);
        $this->assertSame(['', '2026-11', '2026-09'], $values[1]);
        $this->assertStringContainsString('All months', $select[0]);
        // Each row carries its own month and status group for the filter.
        $this->assertStringContainsString("keep('2026-11', 'waiting')", $html);
        $this->assertStringContainsString("keep('2026-11', 'declined')", $html);
        $this->assertStringContainsString("keep('2026-09', 'paid')", $html);
        $this->assertStringContainsString('3 claims, RM 100.00', $html);
    }

    public function test_status_list_has_the_six_choices(): void
    {
        $this->claim('2026-11-03', 'approved', 50);

        preg_match('/<select id="mine-status".*?<\/select>/s', $this->page(), $select);
        preg_match_all('/<option value="([^"]*)"/', $select[0], $values);
        $this->assertSame(['', 'waiting', 'approved', 'paid', 'declined', 'cancelled'], $values[1]);
    }

    public function test_the_form_link_defaults_to_this_month_and_follows_the_chosen_month(): void
    {
        $this->claim('2026-11-03', 'approved', 50);

        $html = $this->page();

        $this->assertMatchesRegularExpression('/<input type="hidden" name="month" value="2026-12" :value="fm \|\| now" data-form-month>/', $html);
        $this->assertStringContainsString('Download form, Dec 2026', $html);
        // The label map the button reads when a month is chosen (@js escapes the quotes).
        $this->assertStringContainsString('\\u00222026-11\\u0022:[\\u0022Nov 2026\\u0022', $html);
    }

    public function test_someone_with_no_claims_gets_no_filter_but_this_months_form(): void
    {
        $html = $this->page();

        $this->assertStringNotContainsString('id="mine-month"', $html);
        $this->assertStringNotContainsString('data-mine-none', $html);
        $this->assertStringContainsString('No claims yet', $html);
        $this->assertStringContainsString('Download form, Dec 2026', $html);
    }
}
