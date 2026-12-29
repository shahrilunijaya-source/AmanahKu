<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\PayrollOpeningFigure;
use App\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Read-only: lists TP3 opening rows that also hold figures only the Take On tab writes
 * (medical_claimed, ea_lines). Until TP3 and take-on became two rows, both screens saved
 * into one row per person per year, so a TP3 person's take-on figures could land in the
 * TP3 row. They still count where they counted before (PCB, payslip YTD, medical cap),
 * but are no longer on Form EA's take-on boxes or shown on the Take On tab, and the TP3
 * form cannot edit them. Moving them is a separate, deliberate correction. Writes nothing.
 */
class ReportMixedOpeningRows extends Command
{
    protected $signature = 'payroll:report-mixed-opening-rows {--tenant= : Company slug (default: every company)}
        {--show-amounts : Print amounts (hidden by default, the output may be passed on)}';

    protected $description = 'Read-only: list TP3 opening rows that also hold Take On figures (medical claimed, EA lines).';

    public function handle(): int
    {
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get()->keyBy('id');
        if ($tenants->isEmpty()) {
            $this->error('Unknown --tenant slug.');

            return self::FAILURE;
        }

        $show = fn (float|string $v) => $this->option('show-amounts') ? (string) $v : '(hidden)';
        $found = PayrollOpeningFigure::withoutGlobalScopes()->whereIn('tenant_id', $tenants->keys())
            ->where('kind', PayrollOpeningFigure::TP3)->orderBy('tenant_id')->orderBy('employee_id')->orderBy('year')->get()
            ->filter(fn (PayrollOpeningFigure $o) => (float) $o->medical_claimed > 0 || ! empty($o->ea_lines))
            ->map(function (PayrollOpeningFigure $o) use ($tenants, $show) {
                $employee = Employee::withoutGlobalScopes()->find($o->employee_id);
                $takeOn = PayrollOpeningFigure::withoutGlobalScopes()->where('tenant_id', $o->tenant_id)
                    ->where('employee_id', $o->employee_id)->where('year', $o->year)->where('kind', PayrollOpeningFigure::TAKEON)->exists();

                return [
                    $tenants[$o->tenant_id]->slug,
                    $o->employee_id,
                    (string) $employee?->staff_id,
                    $employee === null ? '(deleted)' : $employee->name,
                    $o->year,
                    (string) $o->previous_employer,
                    (float) $o->medical_claimed > 0 ? $show((float) $o->medical_claimed) : '—',
                    collect($o->ea_lines ?? [])->map(fn ($v, $box) => $box.'='.$show($v))->implode(', ') ?: '—',
                    $takeOn ? 'yes' : 'no',
                ];
            })->values()->all();

        if ($found === []) {
            $this->info('No TP3 row holds Take On figures. Nothing to check.');

            return self::SUCCESS;
        }

        $this->table(['Company', 'Employee id', 'Staff id', 'Name', 'Year', 'Previous employer', 'Medical claimed', 'EA lines', 'Has take-on row'], $found);
        $this->line(count($found).' row(s). Now: counted in PCB, payslip YTD and the medical cap, not on Form EA\'s take-on boxes. '
            .'Do not key them again on Take On, they would count twice; moving them to the take-on row needs a separate correction. Nothing was changed.');

        return self::SUCCESS;
    }
}
