<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use App\Support\LeaveTypeForm;
use App\Support\LeaveTypeSentence;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The leave type form on Leave Setup, asked as questions (SPEC-20261228-leave-setup-ui).
 * Same fields, same save route, same permission: a type opened and saved untouched keeps
 * every value, rows of the service table add and go, errors land next to the field, and
 * the "this changes N staff" count before saving is right and writes nothing.
 */
class LeaveSetupFormTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $hr;

    private LeaveType $annual;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-28 10:00:00');

        $this->tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $this->hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $this->hr->tenants()->attach($this->tenant->id, ['role' => 'hr']);

        $this->annual = $this->type('Annual', [
            'entitlement' => 16, 'min_notice_days' => 3, 'max_carry_forward' => 7,
            'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentTenant::class)->set(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function type(string $name, array $attributes = []): LeaveType
    {
        return LeaveType::create(['tenant_id' => $this->tenant->id, 'name' => $name] + $attributes);
    }

    private function asHr(): self
    {
        $this->actingAs($this->hr)->withSession(['current_tenant' => $this->tenant->id]);

        return $this;
    }

    private function staff(string $joined, string $role = 'employee'): Employee
    {
        $this->seq++;
        $user = User::create(['name' => "S{$this->seq}", 'email' => "s{$this->seq}@example.com", 'password' => Hash::make('password')]);
        $user->tenants()->attach($this->tenant->id, ['role' => $role]);

        return Employee::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'name' => "S{$this->seq}",
            'status' => 'active', 'workload' => 'green', 'joined_at' => $joined,
        ]);
    }

    /**
     * What the browser posts for a form state, field for field as the Blade form does:
     * the hidden entitlement and carry inputs, the checkboxes only when ticked, and the
     * service rows only when the table is in use, the first one always from 0.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function posted(array $state): array
    {
        $post = [
            '_form' => $state['key'], 'name' => $state['name'], 'entitlement' => $state['ent'],
            'max_carry_forward' => $state['carry'] === 'carry' ? $state['cf'] : ($state['cfZero'] ? '0' : ''),
            'min_notice_days' => $state['notice'], 'monthly_accrual_days' => $state['accrual'],
            'deducts_from_leave_type_id' => $state['from'],
        ];
        foreach (['attach' => 'requires_attachment', 'unplanned' => 'is_unplanned', 'hr' => 'is_hr_granted_only', 'cal' => 'counts_calendar_days'] as $key => $field) {
            if ($state[$key]) {
                $post[$field] = '1';
            }
        }
        foreach ($state['tiers'] as $i => $tier) {
            $post['service_tiers'][$i] = ['years' => $i === 0 ? '0' : $tier['years'], 'days' => $tier['days']];
        }

        return $post;
    }

    /** @return array<string, mixed> */
    private function stateOf(LeaveType $type): array
    {
        app(CurrentTenant::class)->set($this->tenant);
        $state = LeaveTypeForm::state($type->fresh(), LeaveType::orderBy('name')->get());
        app(CurrentTenant::class)->set(null);

        return $state;
    }

    /** @return array<string, mixed> */
    private function saved(LeaveType $type): array
    {
        return collect($type->fresh()->getAttributes())->except(['updated_at', 'created_at'])
            ->map(fn ($v, $k) => $k === 'service_tiers' && $v !== null ? json_decode($v, true) : $v)->all();
    }

    public function test_every_type_opened_and_saved_untouched_keeps_all_its_values(): void
    {
        $types = [
            $this->annual,
            $this->type('Medical', ['entitlement' => 14, 'requires_attachment' => true]),
            $this->type('Emergency', ['entitlement' => 0, 'deducts_from_leave_type_id' => $this->annual->id, 'is_unplanned' => true]),
            $this->type('Replacement', ['entitlement' => 0, 'is_hr_granted_only' => true]),
            $this->type('Unpaid', ['entitlement' => 0, 'is_unpaid' => true]),
            $this->type('Maternity', ['entitlement' => 98, 'requires_attachment' => true, 'counts_calendar_days' => true]),
            // The unusual ones: monthly accrual with a half-day cap, a cap of 0 (not empty),
            // three rows with a half day, a half-day flat total, an emergency type with its
            // own quota and notice days it ignores.
            $this->type('Study', ['entitlement' => 12, 'monthly_accrual_days' => 1.25, 'max_carry_forward' => 2.5]),
            $this->type('Exam', ['entitlement' => 2, 'max_carry_forward' => 0]),
            $this->type('Sick', ['entitlement' => 14, 'max_carry_forward' => 3, 'service_tiers' => [['years' => 0, 'days' => 14], ['years' => 2, 'days' => 18.5], ['years' => 5, 'days' => 22]]]),
            $this->type('Half', ['entitlement' => 0.5]),
            $this->type('Family care', ['entitlement' => 3, 'is_unplanned' => true, 'min_notice_days' => 2]),
        ];

        foreach ($types as $type) {
            $before = $this->saved($type);
            $this->asHr()->post(route('leave.types.update', $type), $this->posted($this->stateOf($type)))
                ->assertRedirect()->assertSessionHasNoErrors();

            $this->assertSame($before, $this->saved($type), $type->name.' changed on an untouched save');
        }

        $this->assertSame(0, AuditLog::where('action', 'Changed leave entitlement rule')->count());
    }

    public function test_a_row_added_to_the_service_table_is_saved_in_order(): void
    {
        $state = $this->stateOf($this->annual);
        $state['tiers'][] = ['years' => '10', 'days' => '20'];

        $this->asHr()->post(route('leave.types.update', $this->annual), $this->posted($state))->assertSessionHasNoErrors();

        $this->assertSame([['years' => 0, 'days' => 15.0], ['years' => 5, 'days' => 18.0], ['years' => 10, 'days' => 20.0]], $this->annual->fresh()->serviceTiers());
    }

    public function test_removing_the_rows_leaves_one_number_for_everyone(): void
    {
        $state = $this->stateOf($this->annual);
        // Removing the last row above 0 turns the table back into one box (removeStep).
        $state['tiers'] = [];

        $this->asHr()->post(route('leave.types.update', $this->annual), $this->posted($state))->assertSessionHasNoErrors();

        $fresh = $this->annual->fresh();
        $this->assertSame([], $fresh->serviceTiers());
        $this->assertSame(16.0, $fresh->entitlement);
        $this->assertSame(3, $fresh->min_notice_days);
        $this->assertSame(7.0, $fresh->max_carry_forward);
    }

    public function test_choosing_lapse_saves_an_empty_cap(): void
    {
        $state = $this->stateOf($this->annual);
        $state['carry'] = 'lapse';

        $this->asHr()->post(route('leave.types.update', $this->annual), $this->posted($state))->assertSessionHasNoErrors();

        $this->assertNull($this->annual->fresh()->max_carry_forward);
    }

    public function test_the_same_year_twice_or_an_empty_number_is_refused_next_to_the_field(): void
    {
        $state = $this->stateOf($this->annual);
        $state['tiers'][1]['years'] = '0';
        $this->asHr()->from('/app/leave-setup')->post(route('leave.types.update', $this->annual), $this->posted($state))
            ->assertSessionHasErrors('service_tiers.1.years');

        $state = $this->stateOf($this->annual);
        $state['tiers'][1]['days'] = '';
        $this->asHr()->from('/app/leave-setup')->post(route('leave.types.update', $this->annual), $this->posted($state))
            ->assertSessionHasErrors('service_tiers.1.days');

        $this->assertSame(18.0, $this->annual->fresh()->serviceTiers()[1]['days']);
    }

    public function test_after_a_refused_save_that_card_opens_with_what_was_typed(): void
    {
        $other = $this->type('Medical', ['entitlement' => 14]);
        $state = $this->stateOf($this->annual);
        $state['tiers'][1] = ['years' => '0', 'days' => '21'];

        $this->asHr()->from('/app/leave-setup')->followingRedirects()
            ->post(route('leave.types.update', $this->annual), $this->posted($state))
            ->assertOk()
            ->assertSee('x-data="{ edit: true }"', false)
            ->assertSee('x-data="{ edit: false }"', false);

        // Only the form that was sent takes the typed values back.
        $this->withSession(['_old_input' => ['_form' => (string) $this->annual->id, 'name' => 'Annual', 'service_tiers' => [['years' => '0', 'days' => '15'], ['years' => '0', 'days' => '21']]]]);
        $this->get('/app/leave-setup');
        $this->assertSame('21', $this->stateOf($this->annual)['tiers'][1]['days'] ?? null);
        $this->assertSame('14', $this->stateOf($other)['ent']);
    }

    public function test_the_page_asks_the_questions_in_both_languages_and_shows_the_rule_in_one_sentence(): void
    {
        $this->type('Emergency', ['entitlement' => 0, 'deducts_from_leave_type_id' => $this->annual->id, 'is_unplanned' => true]);

        $this->asHr()->get('/app/leave-setup')->assertOk()
            ->assertSee('15 days, 18 after 5 years. Carry forward up to 7. 3 days\' notice.')
            ->assertSee('15 hari, 18 selepas 5 tahun. Bawa ke hadapan maksimum 7. Notis 3 hari.')
            ->assertSee('Diambil daripada baki Cuti tahunan, kemudian tanpa gaji. Tanpa notis.')
            ->assertSeeInOrder(['Berapa hari setahun?', 'Baki yang tidak habis?', 'Cara mohon', 'Tetapan lanjutan'])
            ->assertSee('How many days a year?')
            ->assertSee('Simpan perubahan')
            ->assertSee('Tambah baris')
            ->assertSee('?tab=balances', false)
            ->assertDontSee('Terakru bulanan')
            ->assertDontSee('Ditolak dari');
    }

    public function test_the_card_sentence_reads_the_rules_plainly(): void
    {
        $all = collect([$this->annual]);
        $this->assertSame('15 hari, 18 selepas 5 tahun. Bawa ke hadapan maksimum 7. Notis 3 hari.', LeaveTypeSentence::build($this->annual, $all, 'ms'));

        $flat = new LeaveType(['name' => 'Medical', 'entitlement' => 14, 'requires_attachment' => true]);
        $this->assertSame('14 days a year. Unused days lapse on 1 January. Needs a certificate or proof.', LeaveTypeSentence::build($flat, $all, 'en'));

        $accrue = new LeaveType(['name' => 'Study', 'entitlement' => 12, 'monthly_accrual_days' => 1.25, 'max_carry_forward' => 2.5, 'counts_calendar_days' => true]);
        $this->assertSame('12 hari setahun. Diperoleh 1.25 sebulan. Bawa ke hadapan maksimum 2.5. Kira setiap hari kalendar.', LeaveTypeSentence::build($accrue, $all, 'ms'));
    }

    public function test_the_affected_count_is_the_staff_whose_next_year_moves(): void
    {
        $over5 = $this->staff('2019-06-01');
        $under5 = $this->staff('2024-02-01');
        $ownTotal = $this->staff('2018-01-01');
        $notOffered = $this->staff('2017-01-01');
        $unopened = $this->staff('2020-03-01');
        foreach ([$over5, $under5, $unopened] as $e) {
            LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 10]);
        }
        LeaveBalance::create(['employee_id' => $over5->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 18]);
        LeaveBalance::create(['employee_id' => $ownTotal->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 20, 'entitlement' => 20]);
        unset($notOffered);

        // 18 → 20 from 5 years: the person with a 2027 row and the one still to be opened
        // move; under 5 years, a hand-set total and someone not offered Annual do not.
        $state = $this->stateOf($this->annual);
        $state['tiers'][1]['days'] = '20';
        $this->asHr()->postJson(route('leave.types.preview', $this->annual), $this->posted($state))
            ->assertOk()->assertExactJson(['year' => 2027, 'staff' => 2, 'kept' => 0]);

        // Untouched: nobody.
        $this->asHr()->postJson(route('leave.types.preview', $this->annual), $this->posted($this->stateOf($this->annual)))
            ->assertExactJson(['year' => 2027, 'staff' => 0, 'kept' => 0]);

        // It is only a look: nothing saved, nothing audited.
        $this->assertSame(18.0, $this->annual->fresh()->serviceTiers()[1]['days']);
        $this->assertSame(18.0, (float) LeaveBalance::where('employee_id', $over5->id)->where('year', 2027)->value('balance'));
        $this->assertSame(0, AuditLog::count());
    }

    public function test_an_invalid_form_gives_no_count_rather_than_an_error(): void
    {
        $state = $this->stateOf($this->annual);
        $state['tiers'][1]['years'] = '0';

        $this->asHr()->postJson(route('leave.types.preview', $this->annual), $this->posted($state))
            ->assertOk()->assertExactJson(['year' => 2027, 'staff' => null, 'kept' => 0]);
    }

    public function test_only_hr_and_management_may_see_the_count_and_only_for_their_own_types(): void
    {
        $payload = $this->posted($this->stateOf($this->annual));
        foreach (['employee', 'manager'] as $role) {
            $member = $this->staff('2020-01-01', $role);
            $this->actingAs($member->user)->withSession(['current_tenant' => $this->tenant->id])
                ->postJson(route('leave.types.preview', $this->annual), $payload)->assertForbidden();
        }

        $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'initials' => 'OT']);
        $foreign = LeaveType::create(['tenant_id' => $other->id, 'name' => 'Annual', 'entitlement' => 10]);
        $status = $this->asHr()->postJson(route('leave.types.preview', $foreign), $payload)->status();
        $this->assertContains($status, [403, 404]);

        // The save itself keeps its permission too.
        $member = $this->staff('2020-01-01');
        $this->actingAs($member->user)->withSession(['current_tenant' => $this->tenant->id])
            ->post(route('leave.types.update', $this->annual), $payload)->assertForbidden();
    }

    public function test_adding_a_type_uses_the_same_form(): void
    {
        $state = $this->stateOf($this->annual);
        $this->assertSame('Annual', $state['name']);

        app(CurrentTenant::class)->set($this->tenant);
        $new = LeaveTypeForm::state(null, LeaveType::all());
        app(CurrentTenant::class)->set(null);
        $new['name'] = 'Study';
        $new['ent'] = '5';
        $new['carry'] = 'carry';
        $new['cf'] = '2';

        $this->asHr()->post(route('leave.types.store'), $this->posted($new))->assertSessionHasNoErrors();

        $study = LeaveType::withoutGlobalScopes()->where('name', 'Study')->firstOrFail();
        $this->assertSame([5.0, 2.0, 0], [$study->entitlement, $study->max_carry_forward, $study->min_notice_days]);
    }

    public function test_deleting_a_type_in_use_says_why_with_one_neutral_ok(): void
    {
        $staff = $this->staff('2020-01-01');
        LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 10]);
        $this->type('Half', ['entitlement' => 0.5]);

        $page = $this->asHr()->get('/app/leave-setup')->assertOk();
        $page->assertSee('Staf sudah ada baki atau permohonan untuk cuti ini, jadi ia tidak boleh dipadam. Ia kekal dalam senarai.')
            ->assertSee('Staff already have balances or requests for this leave, so it cannot be deleted. It stays in the list.')
            ->assertDontSee('akan hilang')
            ->assertDontSee('would be lost')
            // The in-use card opens the message; the free one still asks before deleting.
            ->assertSee("\$dispatch('lt-in-use'", false)
            ->assertSee('Padam Cuti Half?', false);

        // One button, neutral, in a dialog of its own.
        $html = $page->getContent();
        $dialog = substr($html, strpos($html, '<dialog'), strpos($html, '</dialog>') - strpos($html, '<dialog'));
        $this->assertSame(1, substr_count($dialog, '<button'));
        $this->assertStringContainsString('class="uj-btn-ghost"', $dialog);
        $this->assertStringNotContainsString('uj-btn-primary', $dialog);

        // The server still refuses on its own.
        $this->asHr()->post(route('leave.types.delete', $this->annual))->assertSessionHas('error');
        $this->assertNotNull($this->annual->fresh());
    }

    public function test_a_wrong_row_blanks_the_example_and_its_range_and_save_goes_to_the_first_wrong_field(): void
    {
        $this->asHr()->get('/app/leave-setup')->assertOk()
            ->assertSee("t('Fix the marked rows first.', 'Betulkan baris yang bertanda dahulu.')", false)
            ->assertSee("t('Fill in the days a year first.', 'Isi bilangan hari setahun dahulu.')", false)
            ->assertSee("if (this.rowBad(i) || this.rowBad(i + 1)) return '';", false)
            // Save with errors posts nothing, centres the first wrong field and focuses it.
            ->assertSee('@submit.prevent="submit($event)"', false)
            ->assertSee("el.scrollIntoView({ block: 'center', behavior: 'instant' });", false)
            ->assertSee('el.focus({ preventScroll: true });', false);
    }

    /**
     * Checker fault 1: Annual 0y 15 · 5y 19 · 10y 20 with 17 for 2026 only. Removing the two
     * extra rows keeps the first row, so 2027 follows 15 and 2026 keeps 17.
     */
    public function test_removing_rows_down_to_the_first_keeps_it_and_leaves_the_2026_figure_alone(): void
    {
        $this->annual->update(['entitlement' => 17, 'service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 19], ['years' => 10, 'days' => 20]]]);
        $new = $this->staff('2024-02-01');
        $long = $this->staff('2020-06-01');
        foreach ([[$new, 15], [$long, 19]] as [$e, $days]) {
            LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => $days]);
        }

        // What removeStep() leaves: the first row, its own days, still a table.
        $state = $this->stateOf($this->annual);
        $state['tiers'] = array_slice($state['tiers'], 0, 1);
        $this->assertSame([['years' => '0', 'days' => '15']], $state['tiers']);

        $this->asHr()->postJson(route('leave.types.preview', $this->annual), $this->posted($state))
            ->assertExactJson(['year' => 2027, 'staff' => 1, 'kept' => 0]);
        $this->asHr()->post(route('leave.types.update', $this->annual), $this->posted($state))->assertSessionHasNoErrors();

        $fresh = $this->annual->fresh();
        $this->assertSame([['years' => 0, 'days' => 15.0]], $fresh->serviceTiers());
        $this->assertSame(17.0, $fresh->entitlement);
        $this->assertSame(15.0, (float) LeaveBalance::where('employee_id', $new->id)->where('year', 2027)->value('balance'));
        $this->assertSame(15.0, (float) LeaveBalance::where('employee_id', $long->id)->where('year', 2027)->value('balance'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'Changed leave entitlement rule', 'target' => 'Annual · 0y 15 · 5y 19 · 10y 20 → 0y 15 · 1 balance(s) moved']);

        // Adding a row back and saving again: 2026 still 17, the rows decide 2027.
        $state = $this->stateOf($this->annual);
        $state['tiers'][] = ['years' => '5', 'days' => '19'];
        $this->asHr()->post(route('leave.types.update', $this->annual), $this->posted($state))->assertSessionHasNoErrors();
        $this->assertSame(17.0, $this->annual->fresh()->entitlement);
        $this->assertSame(19.0, (float) LeaveBalance::where('employee_id', $long->id)->where('year', 2027)->value('balance'));

        // The browser side: the first row cannot go, the 2026 figure is never copied in, and
        // focus is moved through the root taken before the row is removed.
        $this->asHr()->get('/app/leave-setup')->assertOk()
            ->assertSee('if (i === 0) return;', false)
            ->assertSee('const root = this.$root;', false)
            ->assertSee("root.querySelector('[data-add-step]')?.focus()", false)
            ->assertDontSee("this.ent = this.ent === '' ? this.tiers[0].days : this.ent", false);
    }

    /**
     * Checker fault 2: switching monthly earning on Annual. People whose 2027 row is not open
     * yet open at 0 instead of 15 or 19 (and back), so they are counted; rows already open
     * keep their figure, and the count says so instead of "nobody changes".
     */
    public function test_switching_monthly_earning_counts_the_unopened_and_names_the_open_ones(): void
    {
        $this->annual->update(['service_tiers' => [['years' => 0, 'days' => 15], ['years' => 5, 'days' => 19]]]);
        $handTyped = $this->staff('2018-01-01');
        LeaveBalance::create(['employee_id' => $handTyped->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 20, 'entitlement' => 20]);
        $open = [];
        foreach (['2024-02-01', '2019-06-01'] as $joined) {
            $open[] = $e = $this->staff($joined);
            LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 10]);
            LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $this->annual->id, 'year' => 2027, 'balance' => 15]);
        }
        foreach (['2025-03-01', '2021-01-01', '2016-05-01'] as $joined) {
            $e = $this->staff($joined);
            LeaveBalance::create(['employee_id' => $e->id, 'leave_type_id' => $this->annual->id, 'year' => 2026, 'balance' => 10]);
        }
        $this->staff('2015-01-01'); // not offered Annual: never counted

        $state = $this->stateOf($this->annual);
        $state['accrual'] = '1.25';
        $this->asHr()->postJson(route('leave.types.preview', $this->annual), $this->posted($state))
            ->assertExactJson(['year' => 2027, 'staff' => 3, 'kept' => 2]);

        $this->asHr()->post(route('leave.types.update', $this->annual), $this->posted($state))->assertSessionHasNoErrors();
        foreach ($open as $e) {
            $this->assertSame(15.0, (float) LeaveBalance::where('employee_id', $e->id)->where('year', 2027)->value('balance'));
        }

        // And off again: the same three open at their rule again, the same two keep theirs.
        $state = $this->stateOf($this->annual->fresh());
        $state['accrual'] = '0';
        $this->asHr()->postJson(route('leave.types.preview', $this->annual), $this->posted($state))
            ->assertExactJson(['year' => 2027, 'staff' => 3, 'kept' => 2]);

        $this->asHr()->get('/app/leave-setup')->assertOk()
            ->assertSee('x-show="affected === 0 && ! kept"', false)
            ->assertSee('kekal dengan angka sedia ada; ia tidak ikut perubahan ini.');
    }

    /** Checker fault 3: live Emergency holds 5.0 and takes from Annual. */
    public function test_saving_a_type_taken_from_another_without_a_change_writes_nothing(): void
    {
        $emergency = $this->type('Emergency', ['entitlement' => 5.0, 'deducts_from_leave_type_id' => $this->annual->id, 'is_unplanned' => true]);
        $chain = $this->type('Chain', ['entitlement' => 0, 'deducts_from_leave_type_id' => $emergency->id]);
        $stamp = $emergency->fresh()->updated_at;
        Carbon::setTestNow('2026-12-29 09:00:00');

        // As MySQL hands the rows back: keys sorted, rows out of order. Still the same rule.
        DB::table('leave_types')->where('id', $this->annual->id)->update(['service_tiers' => '[{"days": 18, "years": 5}, {"days": 15, "years": 0}]']);

        foreach ([$emergency, $chain, $this->annual] as $type) {
            $this->asHr()->post(route('leave.types.update', $type), $this->posted($this->stateOf($type)))
                ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('ok', 'Nothing changed, so nothing was saved.');
        }

        $this->assertSame(5.0, $emergency->fresh()->entitlement);
        $this->assertEquals($stamp, $emergency->fresh()->updated_at);
        $this->assertSame(0, AuditLog::count());

        // A real change to it still saves and keeps the stored 5.
        $state = $this->stateOf($emergency);
        $state['attach'] = true;
        $this->asHr()->post(route('leave.types.update', $emergency), $this->posted($state))->assertSessionHasNoErrors();
        $this->assertSame([5.0, true], [$emergency->fresh()->entitlement, $emergency->fresh()->requires_attachment]);
        $this->assertSame(['Updated leave type'], AuditLog::pluck('action')->all());

        // A new type taken from another still starts at 0.
        $new = $this->posted($this->stateOf($chain));
        $new['name'] = 'Chain two';
        $new['entitlement'] = '4';
        unset($new['_form']);
        $this->asHr()->post(route('leave.types.store'), $new)->assertSessionHasNoErrors();
        $this->assertSame(0.0, LeaveType::withoutGlobalScopes()->where('name', 'Chain two')->value('entitlement') + 0.0);
    }

    public function test_server_errors_are_plain_words_in_english_and_malay(): void
    {
        $state = $this->stateOf($this->annual);
        $state['tiers'][1]['years'] = '0';
        $state['tiers'][2] = ['years' => '10', 'days' => ''];
        $payload = $this->posted($state);

        $this->asHr()->from('/app/leave-setup')->post(route('leave.types.update', $this->annual), $payload)
            ->assertSessionHasErrors([
                'service_tiers.1.years' => 'Row 2: that year of service is already in another row.',
                'service_tiers.2.days' => 'Row 3: enter the days.',
            ]);

        $this->asHr()->withUnencryptedCookie('amanahku-lang', 'ms')->from('/app/leave-setup')->post(route('leave.types.update', $this->annual), $payload)
            ->assertSessionHasErrors([
                'service_tiers.1.years' => 'Baris 2: tahun khidmat itu sudah ada di baris lain.',
                'service_tiers.2.days' => 'Baris 3: isi bilangan hari.',
            ]);

        $payload['service_tiers'] = [['years' => '2', 'days' => '15']];
        $this->asHr()->withUnencryptedCookie('amanahku-lang', 'ms')->from('/app/leave-setup')->post(route('leave.types.update', $this->annual), $payload)
            ->assertSessionHasErrors(['service_tiers' => 'Baris pertama mesti bermula dari 0 tahun, supaya staf baharu juga dapat cuti ini.']);

        $payload['service_tiers'] = [['years' => '0', 'days' => '18.3']];
        $this->asHr()->withUnencryptedCookie('amanahku-lang', 'en')->from('/app/leave-setup')->post(route('leave.types.update', $this->annual), $payload)
            ->assertSessionHasErrors(['service_tiers.0.days' => 'Row 1: use 0 to 366 days, in half days.']);
    }
}
