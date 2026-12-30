<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Controllers\PayrollExportController;
use App\Models\PayrollRun;
use App\Models\Payslip;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Payroll → Payment → Salary Listing: one run laid out like HR's monthly salary sheet.
 * The screen and its Excel download both read the columns, groups and lines from here,
 * so the two cannot drift. Figures are the payroll register's own line.
 */
final class SalaryListing
{
    /**
     * [EN, MS, [[key, EN, MS], ...]]. Reads left to right as the money moves: everything the person
     * receives (basic, other earnings, claims) adding up to Gross salary, then what is taken off adding
     * up to Total deductions, then Net pay = Gross salary - Total deductions, then the employer's share.
     * Keys are PayrollExportController::REGISTER_KEYS. This gross includes claims; the payslip, EPF,
     * SOCSO, PCB and EA keep their own gross without claims.
     */
    public const GROUPS = [
        ['Earnings', 'Pendapatan', [
            ['basic', 'Basic salary', 'Gaji pokok'], ['bonus', 'Bonus', 'Bonus'], ['allowances', 'Allowance', 'Elaun'],
            ['overtime', 'Overtime', 'Lebih masa'], ['other_earnings', 'Others', 'Lain-lain'],
            ['unpaid', 'Unpaid leave', 'Cuti tanpa gaji'], ['claims', 'Claims', 'Tuntutan'], ['gross_salary', 'Gross salary', 'Gaji kasar'],
        ]],
        ['Deductions', 'Potongan', [
            ['epf', 'EPF', 'KWSP'], ['pcb', 'Tax (PCB)', 'Cukai (PCB)'], ['socso', 'SOCSO', 'PERKESO'],
            ['eis', 'EIS', 'SIP'], ['skbbk', 'SKBBK', 'SKBBK'], ['zakat', 'Zakat', 'Zakat'],
            ['advance', 'Advance', 'Pendahuluan'], ['other_deductions', 'Deduction', 'Potongan lain'], ['cp38', 'CP38', 'CP38'],
            ['carried_forward', 'Carried to next month', 'Dibawa ke bulan depan'], ['total_deductions', 'Total deductions', 'Jumlah potongan'],
        ]],
        ['Net', 'Bersih', [['net', 'Net pay', 'Gaji bersih']]],
        ['Employer', 'Majikan', [['epf_er', 'EPF', 'KWSP'], ['socso_er', 'SOCSO', 'PERKESO'], ['eis_er', 'EIS', 'SIP']]],
    ];

    /** Columns set in bold with a quiet tint, on screen and in the file. */
    public const KEY_COLUMNS = ['basic', 'gross_salary', 'total_deductions', 'net'];

    public const DEDUCTION_COLUMNS = ['epf', 'pcb', 'socso', 'eis', 'skbbk', 'zakat', 'advance', 'other_deductions', 'cp38', 'carried_forward', 'total_deductions'];

    /** [EN, MS] note under the Gross salary heading: this gross is not the statutory one. */
    public const GROSS_NOTE = ['includes claims', 'termasuk tuntutan'];

    /** [EN, MS] for the labels around the figures. */
    public const LABELS = [
        'title' => ['Salary listing', 'Senarai gaji'],
        'name' => ['Staff name', 'Nama staf'],
        'staff_id' => ['Staff ID', 'ID staf'],
        'remarks' => ['Remarks', 'Catatan'],
        'total' => ['Total', 'Jumlah'],
        'pay_month' => ['Pay month', 'Bulan gaji'],
        'draft' => ['NOT FINALISED, figures can still change', 'BELUM DIMUKTAMADKAN, angka masih boleh berubah'],
        'generated' => ['Generated', 'Dijana'],
        'page' => ['Page &P of &N', 'Halaman &P daripada &N'],
        'monthly' => ['Monthly', 'Bulanan'],
        'mid_month' => ['Mid month', 'Pertengahan bulan'],
        'bonus' => ['Bonus', 'Bonus'],
        'final' => ['Final pay', 'Gaji akhir'],
    ];

    /**
     * Every figure column in order; `first` marks the first column of its group.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function columns(): array
    {
        $columns = [];
        foreach (self::GROUPS as [, , $groupColumns]) {
            foreach ($groupColumns as $i => $column) {
                $columns[] = [...$column, $i === 0];
            }
        }

        return $columns;
    }

    /**
     * The run's payslips sorted by name, each with its register line keyed by column.
     *
     * @return array{0: EloquentCollection<int, Payslip>, 1: Collection<int, array<string, float>>}
     */
    public static function lines(PayrollRun $run): array
    {
        $payslips = $run->payslips->sortBy(fn (Payslip $p) => $p->employee?->name)->values();

        return [$payslips, $payslips->toBase()->map(fn (Payslip $p) => self::line($p))];
    }

    /**
     * One payslip's register figures keyed by column.
     *
     * @return array<string, float>
     */
    private static function line(Payslip $payslip): array
    {
        return PayrollExportController::registerLine($payslip);
    }

    /** EN or MS label. */
    public static function label(string $key, bool $ms): string
    {
        return self::LABELS[$key][$ms ? 1 : 0];
    }
}
