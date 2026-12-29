<?php

declare(strict_types=1);

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\PayrollOpeningFigure;
use App\Models\PayrollPcbClear;
use App\Models\PayrollRun;
use App\Models\Payslip;

/**
 * Who may get too low a PCB because PcbYearToDate cannot see all their pay this year:
 * current payroll staff with at least one month before the payroll month that has no
 * finalized AmanahKu payslip, no PayrollOpeningFigure row for the year, and no HR
 * "no other pay this year" mark (PayrollPcbClear). Reads only; four queries whatever
 * the head count. Used by the Take On tab and the Process Payroll wizard.
 */
final class PcbMissingPay
{
    private const array MONTHS_EN = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    private const array MONTHS_MS = [1 => 'Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];

    /**
     * The list for each month of $year, keyed by period (Y-m).
     *
     * @return array<string, list<array{id: int, name: string, staff_id: ?string, year: int, joined: bool, own_missing: bool, tp3_gap: bool, no_joined_date: bool, en: string, ms: string, profile_url: string, takeon_url: string}>>
     */
    public function forYear(int $year): array
    {
        $employees = Employee::active()->whereHas('salaryStructure')
            ->where(fn ($q) => $q->whereNull('joined_at')->orWhere('joined_at', '<=', $year.'-12-31'))
            ->orderBy('name')->get(['id', 'name', 'staff_id', 'joined_at']);
        // A take-on row (no previous employer) covers every earlier month; a TP3 row only
        // the months before a joiner started here (PayrollOpeningFigure::isTakeOn()).
        $openings = PayrollOpeningFigure::where('year', $year)->get(['employee_id', 'previous_employer']);
        $covered = $openings->filter(fn (PayrollOpeningFigure $o) => $o->isTakeOn())->pluck('employee_id')
            ->merge(PayrollPcbClear::where('year', $year)->pluck('employee_id'))
            ->map(fn ($id) => (int) $id)->flip();
        $hasTp3 = $openings->reject(fn (PayrollOpeningFigure $o) => $o->isTakeOn())->pluck('employee_id')->map(fn ($id) => (int) $id)->flip();
        $runMonths = PayrollRun::where('status', 'finalized')->countsAsRemuneration()
            ->where('period', 'like', $year.'-%')->pluck('period', 'id')
            ->map(fn (string $p) => (int) substr($p, 5, 2));
        $paid = [];
        foreach (Payslip::whereIn('payroll_run_id', $runMonths->keys())->get(['employee_id', 'payroll_run_id']) as $slip) {
            $paid[$slip->employee_id][$runMonths[$slip->payroll_run_id]] = true;
        }

        $byPeriod = [];
        foreach (range(1, 12) as $month) {
            $period = sprintf('%04d-%02d', $year, $month);
            $byPeriod[$period] = [];
            foreach ($employees as $e) {
                // Covered, or not here yet in this payroll month.
                if ($covered->has($e->id) || ($e->joined_at !== null && $e->joined_at->year === $year && $e->joined_at->month > $month)) {
                    continue;
                }
                $missing = array_values(array_filter($month > 1 ? range(1, $month - 1) : [], fn (int $m) => ! isset($paid[$e->id][$m])));
                if ($missing !== [] && ($row = $this->row($e, $year, $missing, $hasTp3->has($e->id))) !== null) {
                    $byPeriod[$period][] = $row;
                }
            }
        }

        return $byPeriod;
    }

    /** @return list<array{id: int, name: string, staff_id: ?string, year: int, joined: bool, own_missing: bool, tp3_gap: bool, no_joined_date: bool, en: string, ms: string, profile_url: string, takeon_url: string}> */
    public function forPeriod(string $period): array
    {
        return $this->forYear((int) substr($period, 0, 4))[$period] ?? [];
    }

    /**
     * Null when a TP3 already covers everything missing.
     *
     * @param  list<int>  $missing
     * @return array{id: int, name: string, staff_id: ?string, year: int, joined: bool, own_missing: bool, tp3_gap: bool, no_joined_date: bool, en: string, ms: string, profile_url: string, takeon_url: string}|null
     */
    private function row(Employee $e, int $year, array $missing, bool $hasTp3): ?array
    {
        $joined = $e->joined_at !== null && $e->joined_at->year === $year && $e->joined_at->format('m-d') !== '01-01';
        // Months before the joined month are another employer's (TP3); later gaps are ours.
        $ours = $joined ? array_values(array_filter($missing, fn (int $m) => $m >= $e->joined_at->month)) : $missing;
        if ($hasTp3) {
            if ($ours === []) {
                return null;
            }

            // TP3 in, but our own months still missing. One opening row per person per year
            // cannot hold both, so there is nothing to fill in: HR checks it and marks it.
            return $this->shape($e, $year, false, true, true,
                'TP3 is in. Pay for '.$this->months($ours, self::MONTHS_EN).' '.$year.' here is not in the system yet.',
                'TP3 dah ada. Gaji '.$this->months($ours, self::MONTHS_MS).' '.$year.' di sini belum ada dalam sistem.');
        }
        if ($joined) {
            $date = $e->joined_at->day.' %s '.$year;
            $en = sprintf('Joined '.$date.'. If they had pay from another company this year, fill in TP3.', self::MONTHS_EN[$e->joined_at->month]);
            $ms = sprintf('Masuk '.$date.'. Kalau ada gaji dari syarikat lain tahun ini, isi TP3.', self::MONTHS_MS[$e->joined_at->month]);
            if ($ours !== []) {
                $en .= ' No pay for '.$this->months($ours, self::MONTHS_EN).' '.$year.' in the system either.';
                $ms .= ' Tiada gaji '.$this->months($ours, self::MONTHS_MS).' '.$year.' dalam sistem juga.';
            }
        } else {
            $en = 'No pay for '.$this->months($missing, self::MONTHS_EN).' '.$year.' in the system. Fill in Payroll Figures Take On.';
            $ms = 'Tiada gaji '.$this->months($missing, self::MONTHS_MS).' '.$year.' dalam sistem. Isi Angka Pembukaan Gaji.';
            if ($e->joined_at === null) {
                $en = 'Joined date missing. '.$en;
                $ms = 'Tarikh masuk tiada. '.$ms;
            }
        }

        return $this->shape($e, $year, $joined, $ours !== [], false, $en, $ms);
    }

    /** @return array{id: int, name: string, staff_id: ?string, year: int, joined: bool, own_missing: bool, tp3_gap: bool, no_joined_date: bool, en: string, ms: string, profile_url: string, takeon_url: string} */
    private function shape(Employee $e, int $year, bool $joined, bool $ownMissing, bool $tp3Gap, string $en, string $ms): array
    {
        return [
            'id' => $e->id,
            'name' => $e->name,
            'staff_id' => $e->staff_id,
            'year' => $year,
            'joined' => $joined,
            'own_missing' => $ownMissing,
            // TP3 already in and our own months missing: no fill-in link, the button reads "Checked".
            'tp3_gap' => $tp3Gap,
            'no_joined_date' => $e->joined_at === null,
            'en' => $en,
            'ms' => $ms,
            'profile_url' => route('app.screen', 'profile').'?emp='.$e->id.'&tab=experience',
            'takeon_url' => route('app.screen', 'payroll-transaction').'?tab=takeon&emp='.$e->id.'&takeon_year='.$year,
        ];
    }

    /**
     * Months as ranges: [1,2,3,6] gives "Jan–Mar, Jun".
     *
     * @param  list<int>  $months
     * @param  array<int, string>  $names
     */
    private function months(array $months, array $names): string
    {
        $parts = [];
        $start = $prev = $months[0];
        foreach ([...array_slice($months, 1), null] as $m) {
            if ($m === $prev + 1) {
                $prev = $m;

                continue;
            }
            $parts[] = $start === $prev ? $names[$start] : $names[$start].'–'.$names[$prev];
            $start = $prev = $m;
        }

        return implode(', ', $parts);
    }
}
