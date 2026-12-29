<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * HR's decision on one day without clock in: 'unpaid' (cut by the run, if AbsentDays still
 * allows it) or 'paid' with a remark (never cut). Not a clock in and not leave.
 *
 * @property int $employee_id
 * @property Carbon $date
 * @property string $decision
 * @property string|null $remark
 */
class PayrollAbsentDecision extends Model
{
    use BelongsToTenant;

    public const DECISIONS = ['unpaid', 'paid'];

    /** @var list<string> */
    protected $fillable = ['employee_id', 'date', 'decision', 'remark', 'decided_by_id'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Decisions for these people in the month, keyed by employee id then Y-m-d.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, array{decision: string, remark: string|null}>>
     */
    public static function forMonth(array $employeeIds, string $period): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $from = CarbonImmutable::parse($period.'-01');
        $out = [];
        self::query()->whereIn('employee_id', $employeeIds)
            ->where('date', '>=', $from->toDateString())->where('date', '<', $from->addMonth()->toDateString())
            ->get(['employee_id', 'date', 'decision', 'remark'])
            ->each(function (self $d) use (&$out) {
                $out[$d->employee_id][$d->date->toDateString()] = ['decision' => $d->decision, 'remark' => $d->remark];
            });

        return $out;
    }
}
