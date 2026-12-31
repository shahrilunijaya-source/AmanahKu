<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AttendanceIncident;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Claim;
use App\Models\Department;
use App\Models\EasterEgg;
use App\Models\Employee;
use App\Models\EmploymentType;
use App\Models\GreetingLine;
use App\Models\LeaveBalance;
use App\Models\LeaveGrant;
use App\Models\LeaveType;
use App\Models\ManagementMeetingSettings;
use App\Models\Position;
use App\Models\ProfileTestQuestion;
use App\Models\PublicHoliday;
use App\Models\Reaction;
use App\Models\RecurringTask;
use App\Models\StaffLevel;
use App\Models\Tenant;
use App\Models\TimesheetCategory;
use App\Models\WorkDayRule;
use App\Models\WorkSite;
use App\Services\FeatureManager;
use App\Services\Payroll\AccountingJournal;
use App\Services\Payroll\PayrollReadiness;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The current value of each Settings row, read from the same place the screen it opens
 * reads it. Read only. Every count comes back in ONE query (a SELECT of tenant-scoped
 * sub-selects); the work-day rules and the meeting settings add one query each, and the
 * feature values come from FeatureManager's per-request cache. A value that cannot be
 * read shows "–" and the row still opens.
 *
 * Each value is ['en' => …, 'ms' => …] plus an optional second line ('en2', 'ms2') and
 * 'warn' for the amber "a person must act" state.
 */
final class SettingsValues
{
    private const DAYS_EN = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const DAYS_MS = [1 => 'Isnin', 'Selasa', 'Rabu', 'Khamis', 'Jumaat', 'Sabtu', 'Ahad'];

    /** @var array<int, array<string, mixed>> counts per tenant, read once per page */
    private array $counts = [];

    /** @var array<int, WorkWeek> one WorkWeek per tenant, so its rules are read once */
    private array $weeks = [];

    public function __construct(private readonly FeatureManager $features) {}

    /**
     * @param  list<string>  $rowIds  the rows on the page; only these are read
     * @return array<string, array{en:string,ms:string,en2?:string,ms2?:string,warn?:bool}>
     */
    public function for(Tenant $tenant, array $rowIds, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now();
        $c = $this->counts($tenant, $today);
        $f = fn (string $key) => $this->features->value($tenant, $key);
        $values = [];

        foreach ($rowIds as $id) {
            $values[$id] = $this->guarded('row '.$id, fn () => $this->value($id, $tenant, $c, $f, $today), ['en' => '–', 'ms' => '–']);
        }

        return $values;
    }

    /**
     * Every count Settings shows, in one round trip. Each sub-select is built from the
     * model's own query, so the tenant scope applies exactly as on the screens.
     *
     * @return \Closure(string): mixed
     */
    private function counts(Tenant $tenant, CarbonImmutable $today): \Closure
    {
        $row = $this->counts[$tenant->id] ??= $this->readCounts($tenant, $today);

        return function (string $key) use ($row): mixed {
            if (! array_key_exists($key, $row) || $row[$key] instanceof SettingsCountUnavailable) {
                throw $row[$key] ?? new SettingsCountUnavailable("Settings count {$key} is not read");
            }

            return $row[$key];
        };
    }

    /**
     * One round trip for every count. Should it fail (one table or column broken), each
     * count is read on its own, so only the counts that really fail show "–", each logged
     * once.
     *
     * @return array<string, mixed>
     */
    private function readCounts(Tenant $tenant, CarbonImmutable $today): array
    {
        $subs = $this->countQueries($tenant, $today);
        try {
            $query = DB::query();
            foreach ($subs as $key => $sub) {
                $query->selectSub($sub, $key);
            }

            return (array) $query->first();
        } catch (\Throwable) {
            $row = [];
            foreach ($subs as $key => $sub) {
                try {
                    $row[$key] = DB::query()->selectSub($sub, $key)->value($key);
                } catch (\Throwable $e) {
                    $this->logFailure('count '.$key, $e);
                    $row[$key] = new SettingsCountUnavailable("Settings count {$key} could not be read", 0, $e);
                }
            }

            return $row;
        }
    }

    /**
     * Every count Settings shows. Each sub-select is built from the model's own query, so
     * the tenant scope applies exactly as on the screens.
     *
     * @return array<string, \Illuminate\Contracts\Database\Query\Builder|Builder<Model>>
     */
    private function countQueries(Tenant $tenant, CarbonImmutable $today): array
    {
        $count = fn ($query) => $query->selectRaw('count(*)');

        return [
            'branch' => $count(Branch::query()),
            'dept' => $count(Department::query()),
            'level' => $count(StaffLevel::query()),
            'etype' => $count(EmploymentType::query()),
            'pos' => $count(Position::query()),
            'ltypes' => $count(LeaveType::query()),
            'ltypes_carry' => LeaveType::query()->where('max_carry_forward', '>', 0)->selectRaw('count(*)'),
            'lbal' => LeaveBalance::query()->whereIn('employee_id', Employee::query()->select('id'))->selectRaw('count(distinct employee_id)'),
            'lrep' => $count(LeaveGrant::query()->whereBetween('created_at', [$today->startOfMonth(), $today->endOfMonth()])),
            'sites' => $count(WorkSite::query()),
            'arr' => $count(Employee::query()->active()->attendanceTracked()),
            'inc_until' => AttendanceIncident::query()->where('starts_at', '<=', $today)->where('ends_at', '>=', $today)->selectRaw('max(ends_at)'),
            'ts' => $count(TimesheetCategory::query()),
            'roles' => $count(DB::table('tenant_user')->where('tenant_id', $tenant->id)),
            'load_at' => AuditLog::query()->where('action', 'Imported staff')->selectRaw('max(created_at)'),
            'greet_pending' => $count(GreetingLine::query()->whereNull('approved_at')),
            'greet_lines' => $count(GreetingLine::query()->whereNotNull('approved_at')),
            'eggs' => $count(EasterEgg::query()),
            'react_all' => $count(Reaction::query()),
            'react_on' => $count(Reaction::query()->whereNull('retired_at')),
            'recur' => $count(RecurringTask::query()),
            'ptest' => $count(ProfileTestQuestion::query()),
            'hol_this' => $count(PublicHoliday::query()->whereYear('date', $today->year)),
            'hol_next' => $count(PublicHoliday::query()->whereYear('date', $today->year + 1)),
        ];
    }

    /**
     * Run one value, strip card or count; when it fails, log one line and show the fallback.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @param  T  $fallback
     * @return T
     */
    private function guarded(string $source, \Closure $read, mixed $fallback): mixed
    {
        try {
            return $read();
        } catch (SettingsCountUnavailable) {
            return $fallback;
        } catch (\Throwable $e) {
            $this->logFailure($source, $e);

            return $fallback;
        }
    }

    private function logFailure(string $source, \Throwable $e): void
    {
        Log::warning('Settings: '.$source.' could not be read: '.preg_replace('/\s+/', ' ', $e->getMessage()));
    }

    /**
     * @param  \Closure(string): mixed  $c  a count; throws when that count could not be read
     * @param  \Closure(string): mixed  $f
     * @return array{en:string,ms:string,en2?:string,ms2?:string,warn?:bool}
     */
    private function value(string $id, Tenant $tenant, \Closure $c, \Closure $f, CarbonImmutable $today): array
    {
        $n = fn (string $key) => (int) $c($key);

        return match ($id) {
            'profile' => ['en' => (string) $tenant->name, 'ms' => (string) $tenant->name],
            'statutory' => $this->statutory($tenant),
            'features' => $this->same($this->modulesOn($tenant).' on', $this->modulesOn($tenant).' aktif'),
            'security' => [
                'en' => '2FA: '.($f('security.2fa') === 'required' ? 'required' : 'optional').' · Passkey: '.($f('security.passkey') === 'off' ? 'off' : 'optional'),
                'ms' => '2FA: '.($f('security.2fa') === 'required' ? 'wajib' : 'tidak wajib').' · Passkey: '.($f('security.passkey') === 'off' ? 'tidak aktif' : 'pilihan'),
            ],
            'workweek' => $this->workWeek($tenant),
            'special' => $this->saturdays($tenant, SettingsHome::focusYear($today)),
            'holidays' => $this->holidays($n('hol_this'), $n('hol_next'), $today),
            'approval' => filled($tenant->approval_escalation_days)
                ? $this->counted((int) $tenant->approval_escalation_days, 'day', 'days', 'hari')
                : ['en' => 'Off', 'ms' => 'Tidak aktif'],
            'manday' => [
                'en' => config('manday.days_per_month').' days · '.config('manday.hours_per_day').' hours',
                'ms' => config('manday.days_per_month').' hari · '.config('manday.hours_per_day').' jam',
            ],
            'ltypes' => $this->counted($n('ltypes'), 'type', 'types', 'jenis'),
            'lbal' => $this->counted($n('lbal'), 'staff', 'staff', 'staf'),
            'lrep' => ['en' => $n('lrep').' given this month', 'ms' => $n('lrep').' diberi bulan ini'],
            'late' => $this->counted((int) $tenant->late_grace_minutes, 'minute', 'minutes', 'minit'),
            'wfh' => $this->wfh($tenant),
            'sites' => $this->counted($n('sites'), 'site', 'sites', 'lokasi'),
            'arr' => $this->counted($n('arr'), 'staff', 'staff', 'staf'),
            'inc' => $c('inc_until')
                ? ['en' => 'Active until '.Carbon::parse($c('inc_until'))->format('j M, H:i'), 'ms' => 'Aktif hingga '.Carbon::parse($c('inc_until'))->locale('ms')->translatedFormat('j M, H:i'), 'warn' => true]
                : ['en' => 'No active period', 'ms' => 'Tiada tempoh aktif'],
            'ts' => $this->counted($n('ts'), 'category', 'categories', 'kategori'),
            'cutoff' => ['en' => 'Day '.(int) $f('claims.cutoff_day'), 'ms' => 'Hari ke-'.(int) $f('claims.cutoff_day')],
            'medcap' => ['en' => $this->rm($f('claims.medical_cap')).' a year', 'ms' => $this->rm($f('claims.medical_cap')).' setahun'],
            'medrec' => $this->medicalLine($tenant, $today) ?? ['en' => 'No end date', 'ms' => 'Tiada tarikh akhir'],
            'mile' => [
                'en' => 'Car '.$this->rm($f('claims.mileage_rate_car'), 2).' · Motorcycle '.$this->rm($f('claims.mileage_rate_motorcycle'), 2),
                'ms' => 'Kereta '.$this->rm($f('claims.mileage_rate_car'), 2).' · Motosikal '.$this->rm($f('claims.mileage_rate_motorcycle'), 2),
            ],
            'payctl' => $this->payrollControls($tenant),
            'journal' => $this->journal($tenant),
            'branch' => $this->counted($n('branch'), 'branch', 'branches', 'cawangan'),
            'dept' => $this->counted($n('dept'), 'department', 'departments', 'jabatan'),
            'level' => $this->counted($n('level'), 'level', 'levels', 'tahap'),
            'etype' => $this->counted($n('etype'), 'type', 'types', 'jenis'),
            'pos' => $this->counted($n('pos'), 'position', 'positions', 'jawatan'),
            'roles' => $this->counted($n('roles'), 'member', 'members', 'ahli'),
            'load' => $c('load_at')
                ? ['en' => 'Last import: '.Carbon::parse($c('load_at'))->format('j M Y'), 'ms' => 'Import terakhir: '.Carbon::parse($c('load_at'))->locale('ms')->translatedFormat('j M Y')]
                : ['en' => 'No import yet', 'ms' => 'Belum ada import'],
            'greet' => $n('greet_pending') > 0
                ? ['en' => $n('greet_pending').' '.($n('greet_pending') === 1 ? 'suggestion' : 'suggestions').' waiting', 'ms' => $n('greet_pending').' cadangan menunggu']
                : $this->counted($n('greet_lines'), 'line', 'lines', 'baris'),
            'eggs' => $this->counted($n('eggs'), 'item', 'items', 'item'),
            // Reaction::set() seeds the defaults on first read; Settings only reads, so an
            // unseeded company shows the default set it will get.
            // Reaction::set() seeds the defaults on first read; Settings only reads, so a
            // company that never opened a picker shows the default set it will get.
            'react' => ['en' => $this->reactionsOn($c).' of '.Reaction::MAX_ACTIVE, 'ms' => $this->reactionsOn($c).' daripada '.Reaction::MAX_ACTIVE],
            'meet' => $this->meeting($today),
            'recur' => $this->counted($n('recur'), 'schedule', 'schedules', 'jadual'),
            'ptest' => $this->counted($n('ptest'), 'question', 'questions', 'soalan'),
            default => ['en' => '–', 'ms' => '–'],
        };
    }

    /**
     * The "Every year" strip: next year's holidays and working Saturdays (this year's
     * before 1 November), carry forward per leave type, and the medical claim limit. Only
     * what the data says; a card whose screen is off for the company is left out.
     *
     * @return list<array{key:string,row:string,label:array{0:string,1:string},title:array{0:string,1:string},text:array{0:string,1:string},button:array{0:string,1:string},act:bool}>
     */
    public function yearly(Tenant $tenant, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now();
        $c = $this->counts($tenant, $today);
        $year = SettingsHome::focusYear($today);
        $ahead = $year > $today->year;
        $leave = $this->features->screenAllowed($tenant, 'leave-setup');

        // Each card is read on its own: one bad value shows "–" on its card, never a broken page.
        $cards = array_filter([
            'holidays' => $leave ? fn () => $this->holidayCard($c, $year, $ahead, $today) : null,
            'saturdays' => fn () => ['key' => 'saturdays', 'row' => 'special', 'act' => false,
                'label' => ['Working Saturdays', 'Sabtu bekerja'], 'title' => ['Working Saturdays', 'Sabtu bekerja'],
                'text' => $this->saturdayText($tenant, $year), 'button' => ['Check rules', 'Semak peraturan']],
            'leave' => $leave ? fn () => ['key' => 'leave', 'row' => 'ltypes', 'act' => false,
                'label' => ['Leave year', 'Tahun cuti'], 'title' => ['Leave and carry forward', 'Cuti dan bawa ke hadapan'],
                'text' => $this->carryForwardText((int) $c('ltypes')), 'button' => ['Check leave types', 'Semak jenis cuti']] : null,
            'claims' => $this->features->screenAllowed($tenant, 'claims-settings') ? fn () => $this->medicalCard($tenant, $today) : null,
        ]);

        $fallback = [
            'holidays' => ['row' => 'holidays', 'label' => ['Public holidays', 'Cuti umum'], 'button' => ['Check holidays', 'Semak cuti umum']],
            'saturdays' => ['row' => 'special', 'label' => ['Working Saturdays', 'Sabtu bekerja'], 'button' => ['Check rules', 'Semak peraturan']],
            'leave' => ['row' => 'ltypes', 'label' => ['Leave year', 'Tahun cuti'], 'button' => ['Check leave types', 'Semak jenis cuti']],
            'claims' => ['row' => 'medcap', 'label' => ['Claims', 'Tuntutan'], 'button' => ['Check claims', 'Semak tuntutan']],
        ];

        $out = [];
        foreach ($cards as $key => $card) {
            $out[] = $this->guarded('card '.$key, $card, $fallback[$key] + ['key' => $key, 'act' => false,
                'title' => $fallback[$key]['label'], 'text' => ['–', '–']]);
        }

        return $out;
    }

    /**
     * @param  \Closure(string): mixed  $c
     * @return array<string, mixed>
     */
    private function holidayCard(\Closure $c, int $year, bool $ahead, CarbonImmutable $today): array
    {
        $this_ = (int) $c('hol_this');
        $focus = $ahead ? (int) $c('hol_next') : $this_;

        return $ahead && $focus === 0
            ? ['key' => 'holidays', 'row' => 'holidays', 'act' => true,
                'label' => ['Public holidays', 'Cuti umum'],
                'title' => ["Add {$year} holidays", "Tambah cuti umum {$year}"],
                'text' => [$today->year.' has '.$this_.' '.($this_ === 1 ? 'holiday' : 'holidays').'. '.$year.' has none yet. Add them before 1 January.', $today->year.' ada '.$this_.' cuti. '.$year.' belum ada. Tambah sebelum 1 Januari.'],
                'button' => ['Add holidays', 'Tambah cuti umum']]
            : ['key' => 'holidays', 'row' => 'holidays', 'act' => false,
                'label' => ['Public holidays', 'Cuti umum'],
                'title' => $focus > 0 ? ["{$year} holidays are in", "Cuti umum {$year} sudah ada"] : ["{$year} holidays", "Cuti umum {$year}"],
                'text' => $focus > 0
                    ? ["{$year} has {$focus} public ".($focus === 1 ? 'holiday' : 'holidays').'.'.($ahead ? ' Check the list before 1 January.' : ''), "Cuti umum {$year} ada {$focus}.".($ahead ? ' Semak senarai sebelum 1 Januari.' : '')]
                    : ["{$year} has no public holidays yet.", "{$year} belum ada cuti umum."],
                'button' => ['Check holidays', 'Semak cuti umum']];
    }

    /**
     * The yearly medical limit, plus the last receipt date when one is set. Claims go by the
     * receipt date (ClaimController), so receipts up to that date can still be claimed
     * afterwards under the limit: the card never says "closed".
     *
     * @return array<string, mixed>
     */
    private function medicalCard(Tenant $tenant, CarbonImmutable $today): array
    {
        $cap = $this->rm($this->features->value($tenant, 'claims.medical_cap'));
        $line = $this->medicalLine($tenant, $today);

        return ['key' => 'claims', 'row' => 'medcap', 'act' => false,
            'label' => ['Claims', 'Tuntutan'], 'title' => ['Medical claim limit', 'Had tuntutan perubatan'],
            'text' => [
                $cap.' for each person this year.'.($line ? ' '.$line['en'].'.' : ''),
                $cap.' bagi setiap orang tahun ini.'.($line ? ' '.$line['ms'].'.' : ''),
            ],
            'button' => ['Check claims', 'Semak tuntutan']];
    }

    /**
     * "2027 has 12 working Saturdays, one a month, 10:00 to 14:00." The rhythm and hours
     * are named only when one every-month Saturday rule makes them.
     *
     * @return array{0:string,1:string}
     */
    private function saturdayText(Tenant $tenant, int $year): array
    {
        $n = $this->saturdayCount($tenant, $year);
        if ($n === 0) {
            return ["{$year} has no working Saturdays.", "{$year} tiada Sabtu bekerja."];
        }

        $rules = WorkDayRule::query()->where('weekday', 6)->whereNull('month')->get();
        $en = "{$year} has {$n} working ".($n === 1 ? 'Saturday' : 'Saturdays');
        $ms = "{$year} ada {$n} Sabtu bekerja";
        if ($rules->count() === 1 && ! in_array(6, $this->week($tenant)->workingDays(), true)) {
            $rule = $rules->first();
            $k = count((array) $rule->weeks);
            $words = [1 => ['one', 'satu'], 2 => ['two', 'dua'], 3 => ['three', 'tiga'], 4 => ['four', 'empat']];
            if (isset($words[$k])) {
                $en .= ', '.$words[$k][0].' a month';
                $ms .= ', '.$words[$k][1].' sebulan';
            }
            $en .= ', '.$rule->startHhmm().' to '.$rule->endHhmm();
            $ms .= ', '.$rule->startHhmm().' hingga '.$rule->endHhmm();
        }

        return [$en.'.', $ms.'.'];
    }

    /**
     * Carry forward is set per leave type (max_carry_forward); the card names the types
     * that carry and never gives one number for all.
     *
     * @return array{0:string,1:string}
     */
    private function carryForwardText(int $types): array
    {
        $carry = LeaveType::query()->where('max_carry_forward', '>', 0)->orderBy('name')->get(['name', 'max_carry_forward']);
        $en = 'The leave year is the calendar year.';
        $ms = 'Tahun cuti ialah tahun kalendar.';
        if ($carry->isEmpty()) {
            return [$en.' No leave type carries forward.', $ms.' Tiada jenis cuti dibawa ke hadapan.'];
        }

        $days = fn ($t) => rtrim(rtrim(number_format((float) $t->max_carry_forward, 1), '0'), '.');
        $en .= ' '.$carry->map(fn ($t) => $t->name.' carries forward up to '.$days($t).' days')->implode(', ').'.';
        $ms .= ' '.$carry->map(fn ($t) => $t->name.' dibawa ke hadapan sehingga '.$days($t).' hari')->implode(', ').'.';
        $others = $types - $carry->count();
        if ($others > 0) {
            $en .= ' '.($others === 1 ? 'The other type carries none.' : "The other {$others} types carry none.");
            $ms .= " {$others} jenis lain tidak dibawa.";
        }

        return [$en, $ms];
    }

    /** @param \Closure(string): mixed $c */
    private function reactionsOn(\Closure $c): int
    {
        return (int) $c('react_all') === 0 ? count(Reaction::DEFAULTS) : (int) $c('react_on');
    }

    /** @return array{en:string,ms:string} "3 branches" / "3 cawangan". */
    private function counted(int $n, string $one, string $many, string $ms): array
    {
        return ['en' => $n.' '.($n === 1 ? $one : $many), 'ms' => $n.' '.$ms];
    }

    /**
     * The sentence for claims.medical_last_date, or null when no date is set. Claims go by
     * the receipt date: before the date, receipts after it go to the medical panel; after
     * it, only receipts up to it can still be claimed. A stored value that is not a
     * Y-m-d date throws, so its row and card show "–".
     *
     * @return array{en: string, ms: string}|null
     */
    private function medicalLine(Tenant $tenant, CarbonImmutable $today): ?array
    {
        $raw = Claim::medicalLastDate($tenant);
        if ($raw === null) {
            return null;
        }
        $last = CarbonImmutable::createFromFormat('!Y-m-d', $raw);
        if ($last === null || $last->format('Y-m-d') !== $raw) {
            throw new \UnexpectedValueException('claims.medical_last_date is not a Y-m-d date');
        }
        $en = $last->format('j M Y');
        $ms = $last->locale('ms')->translatedFormat('j M Y');

        return $today->toDateString() > $raw
            ? ['en' => 'Only receipts up to '.$en.' can be claimed', 'ms' => 'Hanya resit hingga '.$ms.' boleh dituntut']
            : ['en' => 'Receipts after '.$en.' go to the medical panel', 'ms' => 'Resit selepas '.$ms.' guna panel perubatan'];
    }

    /** @return array{en:string,ms:string} */
    private function same(string $en, string $ms): array
    {
        return ['en' => $en, 'ms' => $ms];
    }

    private function rm(mixed $amount, int $decimals = 0): string
    {
        $amount = (float) $amount;
        $decimals = $decimals === 0 && floor($amount) !== $amount ? 2 : $decimals;

        return 'RM '.number_format($amount, $decimals);
    }

    /** Modules switched on, counting the ones the Modules card lists (descoped ones only when on). */
    private function modulesOn(Tenant $tenant): int
    {
        return count(array_filter(array_keys(Features::MODULES), fn (string $key) => $this->features->enabled($tenant, $key)));
    }

    /** Same rule that refuses a payroll run (PayrollReadiness::employerGaps). */
    private function statutory(Tenant $tenant): array
    {
        $gaps = app(PayrollReadiness::class)->employerGaps($tenant);
        if ($gaps === []) {
            return ['en' => 'Complete', 'ms' => 'Lengkap'];
        }

        // "No. E LHDN" is the LHDN employer number (E number), written in full so it does not
        // read as a cut word. Two names at most, then "and 1 more", so the row stays short.
        $names = [
            'EPF employer number' => ['EPF number', 'No. KWSP'],
            'SOCSO employer code' => ['SOCSO code', 'kod PERKESO'],
            "Employer's TIN (E number)" => ['LHDN E number', 'No. E LHDN'],
            'HRD Corp registration number' => ['HRD Corp number', 'No. HRD Corp'],
        ];
        $list = function (int $i, string $and, string $more) use ($gaps, $names): string {
            $shown = array_map(fn ($g) => $names[$g][$i] ?? $g, array_slice($gaps, 0, 2));
            $rest = count($gaps) - count($shown);

            return implode(', ', $shown).($rest > 0 ? ' '.$and.' '.$rest.' '.$more : '');
        };
        $en = $list(0, 'and', 'more');
        $ms = $list(1, 'dan', 'lagi');

        return ['en' => 'Incomplete: '.$en, 'ms' => 'Belum lengkap: '.$ms, 'en2' => 'Payroll cannot start', 'ms2' => 'Gaji tidak boleh bermula', 'warn' => true];
    }

    /** "Monday to Friday" for a run of days, otherwise the days listed. */
    private function workWeek(Tenant $tenant): array
    {
        $days = $this->week($tenant)->workingDays();
        if ($days === []) {
            return ['en' => 'No working days', 'ms' => 'Tiada hari bekerja'];
        }
        $run = $days === range($days[0], end($days)) && count($days) > 2;

        return $run
            ? ['en' => self::DAYS_EN[$days[0]].' to '.self::DAYS_EN[end($days)], 'ms' => self::DAYS_MS[$days[0]].' hingga '.self::DAYS_MS[end($days)]]
            : ['en' => implode(', ', array_map(fn ($d) => self::DAYS_EN[$d], $days)), 'ms' => implode(', ', array_map(fn ($d) => self::DAYS_MS[$d], $days))];
    }

    /** @return array{en:string,ms:string} "12 Saturdays in 2027". */
    private function saturdays(Tenant $tenant, int $year): array
    {
        $n = $this->saturdayCount($tenant, $year);

        return $n === 0
            ? ['en' => 'No working Saturdays in '.$year, 'ms' => 'Tiada Sabtu bekerja pada '.$year]
            : ['en' => $n.' '.($n === 1 ? 'Saturday' : 'Saturdays').' in '.$year, 'ms' => $n.' Sabtu pada '.$year];
    }

    /**
     * Saturdays that are working days in the year, by the same rules the leave and
     * timesheet counts use (WorkWeek: special-day rules, a listed Saturday, legacy TOT).
     */
    private function saturdayCount(Tenant $tenant, int $year): int
    {
        $week = $this->week($tenant);
        $n = 0;
        for ($day = CarbonImmutable::create($year, 1, 1)->modify('first saturday of january '.$year); $day->year === $year; $day = $day->addWeek()) {
            if ($week->isWorkingDay($day)) {
                $n++;
            }
        }

        return $n;
    }

    private function week(Tenant $tenant): WorkWeek
    {
        return $this->weeks[$tenant->id] ??= WorkWeek::for($tenant);
    }

    /** "2026: 18 · 2027: 15"; from 1 November an empty next year is amber. */
    private function holidays(int $thisYear, int $nextYear, CarbonImmutable $today): array
    {
        $y = $today->year;
        $en = "{$y}: {$thisYear}";
        $ms = "{$y}: {$thisYear}";
        if ($nextYear > 0) {
            return ['en' => $en.' · '.($y + 1).': '.$nextYear, 'ms' => $ms.' · '.($y + 1).': '.$nextYear];
        }
        if (SettingsHome::lookingAhead($today)) {
            return ['en' => $en.' · '.($y + 1).': none yet', 'ms' => $ms.' · '.($y + 1).': belum ada', 'warn' => true];
        }

        return ['en' => $en, 'ms' => $ms];
    }

    private function wfh(Tenant $tenant): array
    {
        $hhmm = fn ($t) => $t ? substr((string) $t, 0, 5) : null;
        $start = $hhmm($tenant->wfh_work_start);
        $end = $hhmm($tenant->wfh_work_end);
        $min = $tenant->wfh_min_hours !== null ? rtrim(rtrim(number_format((float) $tenant->wfh_min_hours, 1), '0'), '.') : null;

        if (! $start && ! $end && $min === null) {
            return ['en' => 'Not set', 'ms' => 'Belum ditetapkan'];
        }

        $en = [];
        $ms = [];
        if ($start || $end) {
            $en[] = ($start ?? '–').' to '.($end ?? '–');
            $ms[] = ($start ?? '–').' hingga '.($end ?? '–');
        }
        if ($min !== null) {
            $en[] = 'at least '.$min.' hours';
            $ms[] = 'sekurang-kurangnya '.$min.' jam';
        }

        return ['en' => implode(' · ', $en), 'ms' => implode(' · ', $ms)];
    }

    private function payrollControls(Tenant $tenant): array
    {
        $approval = $this->features->enabled($tenant, 'payroll.four_eyes');
        $levy = (string) ($this->features->value($tenant, 'payroll.hrdf') ?? 'off');

        return [
            'en' => 'Approval '.($approval ? 'on' : 'off').' · Levy '.($levy === 'off' ? 'off' : $levy.'%'),
            'ms' => 'Kelulusan '.($approval ? 'aktif' : 'tidak aktif').' · Levi '.($levy === 'off' ? 'tiada' : $levy.'%'),
        ];
    }

    private function journal(Tenant $tenant): array
    {
        $set = count(array_filter((array) ($tenant->journal_accounts ?? []), 'filled'));
        $total = count(AccountingJournal::LINES);

        return ['en' => "{$set} of {$total} filled", 'ms' => "{$set} daripada {$total} diisi"];
    }

    private function meeting(CarbonImmutable $today): array
    {
        $s = ManagementMeetingSettings::forTenant();
        $time = Carbon::createFromFormat('H:i', substr((string) $s->meeting_time, 0, 5));
        $en = self::DAYS_EN[(int) $s->meeting_day].', '.$time->format('g:i a');
        $ms = self::DAYS_MS[(int) $s->meeting_day].', '.$time->format('g:i').' '.match (true) {
            $time->hour < 12 => 'pagi', $time->hour < 14 => 'tengah hari', $time->hour < 19 => 'petang', default => 'malam'
        };

        if ($s->paused_until !== null && $s->paused_until->gte($today->startOfDay())) {
            return ['en' => $en, 'ms' => $ms, 'en2' => 'Paused until '.$s->paused_until->format('j M'), 'ms2' => 'Dijeda hingga '.$s->paused_until->locale('ms')->translatedFormat('j M')];
        }

        return ['en' => $en, 'ms' => $ms];
    }
}
