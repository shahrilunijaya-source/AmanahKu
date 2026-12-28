<?php

declare(strict_types=1);

use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\WorkDayRule;
use App\Tenancy\CurrentTenant;
use App\Timesheet\WeekReconciler;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Unijaya's 2027 calendar from the two HR memos Adri sent on 29 Dec 2026, in place
 * before 1 January: the 15 Kuala Lumpur public holidays (memo 11 Dec 2026), and the
 * working Saturdays (memo 24 Dec 2026): week 1 of every month, 10:00-14:00, half a day,
 * moved to week 2 in January, February and May and to week 3 in March.
 *
 * Unijaya only, found by its production slug. A date that already has any holiday is left
 * exactly as it is. A one-month Saturday rule HR already entered is left as HR set it, and
 * that is noted in the audit log.
 *
 * Work-day rules have no date range, so changing the every-month Saturday rule or the
 * work week also re-describes every past Saturday (which ones were working days, and how
 * much). Attendance records keep what was judged at the punch (expected start, minimum
 * hours, late status, flags), but the attendance report and the timesheet capacity read
 * the rules. So the Saturdays are set by whichever path keeps the past as it is:
 *  - rule: the every-month rule is already week 1 and half (what live should have). Only
 *    its hours change, to 10:00-14:00; the same past days stay half working days.
 *  - tot: no every-month rule and the legacy tot_saturday flag on. The rule is created
 *    (week 1, half) and the flag cleared: the same past days.
 *  - per-month: anything else (no rule and no flag, or a rule HR has edited). The
 *    every-month rule is left alone and each 2027 month gets its own one-month rule, so
 *    2027 is right and the past does not move.
 * Saturday listed in work_days, or the flag on next to a rule, is never changed here:
 * clearing either would move past Saturdays. One audit row says HR must decide.
 *
 * Each holiday added reconciles the saved timesheet weeks holding it, exactly as adding
 * it on Leave Setup does (LeaveSetupController::storeHoliday), with Unijaya bound as the
 * current tenant so those queries stay inside Unijaya. The week of 1 January 2027 starts
 * on 28 Dec 2026, so such weeks can already exist.
 *
 * Every write is an audit row. Running it twice adds nothing. down() removes only what
 * up() wrote and nobody has changed since, and audits that too. No leave request,
 * balance or attendance record is touched; stored leave day counts are not recounted.
 * One plain line in the deploy log says which path ran and what was added or kept.
 */
return new class extends Migration
{
    private const SLUG = 'unijaya-resources-sdn-bhd';

    private const ADDED_HOLIDAY = 'Added public holiday (release 2026-12-29)';

    private const SET_RULE = 'Set working Saturday (release 2026-12-29)';

    private const KEPT_RULE = 'Kept working Saturday set by HR (release 2026-12-29)';

    private const SET_WEEK = 'Set work week (release 2026-12-29)';

    private const HR_DECIDES = 'Working Saturdays: HR to decide (release 2026-12-29)';

    /** What the run did, for the deploy log line (and the tests). @var array<string, int|string> */
    public array $summary = [];

    /** @var array<string, string> */
    private const HOLIDAYS = [
        '2027-01-01' => "New Year's Day",
        '2027-02-01' => 'Federal Territory Day',
        '2027-02-06' => 'Chinese New Year (Day 1)',
        '2027-02-07' => 'Chinese New Year (Day 2)',
        '2027-02-08' => 'Replacement Holiday – Chinese New Year',
        '2027-02-24' => 'Nuzul Al-Quran',
        '2027-03-10' => 'Hari Raya Aidilfitri (Day 1)',
        '2027-03-11' => 'Hari Raya Aidilfitri (Day 2)',
        '2027-05-01' => 'Labour Day',
        '2027-05-17' => 'Hari Raya Haji',
        '2027-06-07' => "Yang di-Pertuan Agong's Birthday",
        '2027-08-31' => 'National Day (Merdeka)',
        '2027-09-16' => 'Malaysia Day',
        '2027-10-28' => 'Deepavali',
        '2027-12-25' => 'Christmas Day',
    ];

    /** The Saturday that works in each month of 2027 (week 1 unless the memo moves it). @var array<string, int> */
    private const MONTH_WEEKS = ['2027-01' => 2, '2027-02' => 2, '2027-03' => 3, '2027-04' => 1, '2027-05' => 2, '2027-06' => 1,
        '2027-07' => 1, '2027-08' => 1, '2027-09' => 1, '2027-10' => 1, '2027-11' => 1, '2027-12' => 1];

    private const START = '10:00:00';

    private const END = '14:00:00';

    public function up(): void
    {
        $tenant = Tenant::where('slug', self::SLUG)->first();
        if ($tenant === null) {
            return;
        }

        $this->asTenant($tenant, function () use ($tenant): void {
            DB::transaction(function () use ($tenant): void {
                $this->summary = ['path' => '', 'holidays_added' => 0, 'holidays_kept' => 0, 'rules_added' => 0, 'rules_updated' => 0, 'rules_kept' => 0];

                // The Saturday rules first, so the timesheet weeks the holidays reconcile are
                // rebuilt under the 2027 calendar as a whole.
                $this->setSaturdays($tenant);
                $tenant->refresh();

                foreach (self::HOLIDAYS as $date => $name) {
                    $this->addHoliday($tenant, $date, $name);
                }
            });
        });

        $days = array_map('intval', (array) $tenant->fresh()?->work_days);
        $s = $this->summary;
        $line = 'calendar-2027 (Unijaya): Saturday path '.$s['path']
            .'; holidays added '.$s['holidays_added'].', kept '.$s['holidays_kept']
            .'; Saturday rules added '.$s['rules_added'].', updated '.$s['rules_updated'].', kept '.$s['rules_kept']
            .'; Saturday in work_days: '.(in_array(6, $days, true) ? 'yes (HR to decide)' : 'no')
            .($tenant->fresh()?->tot_saturday ? '; TOT flag on next to a rule (HR to decide)' : '').'.';
        $this->summary['line'] = $line;
        if (! app()->runningUnitTests()) {
            fwrite(STDOUT, $line.PHP_EOL);
        }
    }

    /** Picks the path that keeps past Saturdays as they are (see the class comment). */
    private function setSaturdays(Tenant $tenant): void
    {
        $every = DB::table('work_day_rules')->where('tenant_id', $tenant->id)->where('weekday', 6)->whereNull('month')->orderBy('id')->first();
        $values = $every ? $this->ruleValues($every) : null;
        $row = DB::table('tenants')->where('id', $tenant->id)->first(['work_days', 'tot_saturday']);
        $tot = (bool) $row->tot_saturday;

        if ($values !== null && $values['weeks'] === [1] && $values['counts'] === WorkDayRule::HALF) {
            $this->summary['path'] = 'rule (every-month rule set to 10:00-14:00)';
            $this->setRule($tenant, null, [1]);
        } elseif ($every === null && $tot) {
            $this->summary['path'] = 'tot (every-month rule created from the TOT flag)';
            $this->setRule($tenant, null, [1]);
            DB::table('tenants')->where('id', $tenant->id)->update(['tot_saturday' => false]);
            $this->audit($tenant, self::SET_WEEK, Tenant::class, $tenant->id, 'tot_saturday',
                'TOT Saturday flag · on → off (the every-month working Saturday rule replaces it)', '1', '0');
            $tot = false;
        } else {
            $this->summary['path'] = 'per-month (every-month rule left as it is)';
        }

        // The four moved months always; in the per-month path every 2027 month.
        foreach (self::MONTH_WEEKS as $month => $week) {
            if ($week !== 1 || str_starts_with($this->summary['path'], 'per-month')) {
                $this->setRule($tenant, $month, [$week]);
            }
        }

        $days = array_map('intval', (array) json_decode((string) ($row->work_days ?? '[]'), true));
        foreach (['work_days' => in_array(6, $days, true), 'tot_saturday' => $tot] as $field => $set) {
            if ($set && ! DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action', self::HR_DECIDES)->where('field', $field)->exists()) {
                $this->audit($tenant, self::HR_DECIDES, Tenant::class, $tenant->id, $field,
                    ($field === 'work_days' ? 'Saturday is a listed work day' : 'The TOT Saturday flag is on next to a rule')
                    .': not changed, since past Saturdays would move. The 2027 working Saturdays are not right until HR decides.', null, null);
            }
        }
    }

    public function down(): void
    {
        $tenant = Tenant::where('slug', self::SLUG)->first();
        if ($tenant === null) {
            return;
        }

        $this->asTenant($tenant, function () use ($tenant): void {
            DB::transaction(function () use ($tenant): void {
                $written = DB::table('audit_logs')->where('tenant_id', $tenant->id)
                    ->whereIn('action', [self::ADDED_HOLIDAY, self::SET_RULE, self::SET_WEEK])
                    ->orderByDesc('id')->get();

                foreach ($written as $log) {
                    $tenant->refresh();
                    match ($log->action) {
                        self::ADDED_HOLIDAY => $this->removeHoliday($tenant, $log),
                        self::SET_RULE => $this->revertRule($tenant, $log),
                        default => $this->revertWeek($tenant, $log),
                    };
                }
            });
        });
    }

    private function addHoliday(Tenant $tenant, string $date, string $name): void
    {
        if (DB::table('public_holidays')->where('tenant_id', $tenant->id)->whereDate('date', $date)->exists()) {
            $this->summary['holidays_kept']++;

            return;
        }
        $this->summary['holidays_added']++;

        $id = DB::table('public_holidays')->insertGetId([
            'tenant_id' => $tenant->id, 'name' => $name, 'date' => $date, 'state' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // As Leave Setup does: push the holiday into weeks already saved for it.
        $reconciled = app(WeekReconciler::class)->reconcileForHolidayDate($date);

        $this->audit($tenant, self::ADDED_HOLIDAY, PublicHoliday::class, $id, 'date',
            $name.' '.$date.' · '.$reconciled.' timesheet weeks reconciled', null, json_encode(['date' => $date, 'name' => $name]));
    }

    private function removeHoliday(Tenant $tenant, object $log): void
    {
        $wrote = (array) json_decode((string) $log->new_value, true);
        $row = DB::table('public_holidays')->where('id', $log->subject_id)->where('tenant_id', $tenant->id)->first();
        if ($row === null || substr((string) $row->date, 0, 10) !== $wrote['date'] || $row->name !== $wrote['name']) {
            return;
        }

        DB::table('public_holidays')->where('id', $row->id)->delete();
        $reconciled = app(WeekReconciler::class)->reconcileForHolidayDate($wrote['date']);
        $this->audit($tenant, 'Removed public holiday (rollback of 2026-12-29 release)', PublicHoliday::class, $row->id, 'date',
            $wrote['name'].' '.$wrote['date'].' · '.$reconciled.' timesheet weeks reconciled', $log->new_value, null);
    }

    /**
     * The Saturday rule for every month ($month null) or one month. The every-month rule is
     * set to the memo's values; a one-month rule HR already has is kept and noted.
     *
     * @param  list<int>  $weeks
     */
    private function setRule(Tenant $tenant, ?string $month, array $weeks): void
    {
        $target = ['weeks' => $weeks, 'start_time' => self::START, 'end_time' => self::END, 'counts' => WorkDayRule::HALF];
        $rule = DB::table('work_day_rules')->where('tenant_id', $tenant->id)->where('weekday', 6)
            ->when($month === null, fn ($q) => $q->whereNull('month'), fn ($q) => $q->where('month', $month))
            ->orderBy('id')->first();
        $label = 'Saturday '.($month ?? 'every month');

        if ($rule === null) {
            $id = DB::table('work_day_rules')->insertGetId(['tenant_id' => $tenant->id, 'weekday' => 6, 'month' => $month,
                'weeks' => json_encode($weeks), 'start_time' => self::START, 'end_time' => self::END, 'counts' => WorkDayRule::HALF,
                'created_at' => now(), 'updated_at' => now()]);
            $this->summary['rules_added']++;
            $this->audit($tenant, self::SET_RULE, WorkDayRule::class, $id, 'rule',
                $label.' · none → '.$this->ruleText($target), null, json_encode($target));

            return;
        }

        $current = $this->ruleValues($rule);
        if ($current == $target) {
            $this->summary['rules_kept']++;

            return;
        }

        if ($month !== null) {
            $this->summary['rules_kept']++;
            // HR's own decision for that month stands; say so once.
            if (! DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('action', self::KEPT_RULE)->where('subject_id', $rule->id)->exists()) {
                $this->audit($tenant, self::KEPT_RULE, WorkDayRule::class, $rule->id, 'rule',
                    $label.' · kept '.$this->ruleText($current).' (memo: '.$this->ruleText($target).')', json_encode($current), json_encode($current));
            }

            return;
        }

        $this->summary['rules_updated']++;
        DB::table('work_day_rules')->where('id', $rule->id)->update(['weeks' => json_encode($weeks), 'start_time' => self::START,
            'end_time' => self::END, 'counts' => WorkDayRule::HALF, 'updated_at' => now()]);
        $this->audit($tenant, self::SET_RULE, WorkDayRule::class, $rule->id, 'rule',
            $label.' · '.$this->ruleText($current).' → '.$this->ruleText($target), json_encode($current), json_encode($target));
    }

    private function revertRule(Tenant $tenant, object $log): void
    {
        $rule = DB::table('work_day_rules')->where('id', $log->subject_id)->where('tenant_id', $tenant->id)->first();
        if ($rule === null || $this->ruleValues($rule) != json_decode((string) $log->new_value, true)) {
            return;
        }

        $label = 'Saturday '.($rule->month ?? 'every month');
        if ($log->old_value === null) {
            DB::table('work_day_rules')->where('id', $rule->id)->delete();
        } else {
            $old = (array) json_decode((string) $log->old_value, true);
            DB::table('work_day_rules')->where('id', $rule->id)->update(['weeks' => json_encode($old['weeks']), 'start_time' => $old['start_time'],
                'end_time' => $old['end_time'], 'counts' => $old['counts'], 'updated_at' => now()]);
        }
        $this->audit($tenant, 'Reverted working Saturday (rollback of 2026-12-29 release)', WorkDayRule::class, $rule->id, 'rule',
            $label.' · '.$this->ruleText((array) json_decode((string) $log->new_value, true)).' → '.($log->old_value === null ? 'none' : $this->ruleText((array) json_decode((string) $log->old_value, true))),
            $log->new_value, $log->old_value);
    }

    private function revertWeek(Tenant $tenant, object $log): void
    {
        $row = DB::table('tenants')->where('id', $tenant->id)->first(['work_days', 'tot_saturday']);
        $current = $log->field === 'work_days'
            ? json_encode(array_map('intval', (array) json_decode((string) $row->work_days, true)))
            : ((bool) $row->tot_saturday ? '1' : '0');
        if ($current !== $log->new_value) {
            return;
        }

        DB::table('tenants')->where('id', $tenant->id)->update([$log->field => $log->field === 'work_days' ? $log->old_value : (bool) $log->old_value]);
        $this->audit($tenant, 'Reverted work week (rollback of 2026-12-29 release)', Tenant::class, $tenant->id, $log->field,
            $log->field.' · '.$log->new_value.' → '.$log->old_value, $log->new_value, $log->old_value);
    }

    /** @return array{weeks: list<int>, start_time: string, end_time: string, counts: string} */
    private function ruleValues(object $rule): array
    {
        return [
            'weeks' => array_map('intval', (array) json_decode((string) $rule->weeks, true)),
            'start_time' => substr((string) $rule->start_time, 0, 5).':00',
            'end_time' => substr((string) $rule->end_time, 0, 5).':00',
            'counts' => (string) $rule->counts,
        ];
    }

    /** "week 1, 10:00-14:00, half" */
    private function ruleText(array $values): string
    {
        return 'week '.implode(', ', $values['weeks']).', '.substr($values['start_time'], 0, 5).'-'.substr($values['end_time'], 0, 5).', '.$values['counts'];
    }

    private function asTenant(Tenant $tenant, Closure $work): void
    {
        $current = app(CurrentTenant::class);
        $before = $current->get();
        $current->set($tenant);
        try {
            $work();
        } finally {
            $current->set($before);
        }
    }

    private function audit(Tenant $tenant, string $action, string $subjectType, int $subjectId, string $field, string $target, ?string $old, ?string $new): void
    {
        DB::table('audit_logs')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => null,
            'actor_name' => 'System (release)',
            'action' => $action,
            'target' => mb_substr($target, 0, 255),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'field' => $field,
            'old_value' => $old,
            'new_value' => $new,
            'source' => 'migration',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
