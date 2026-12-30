<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employment event (hired, confirmed, updated, resigned, rehired). Append-only: the
 * Timeline tab is built from these rows, so a row is never edited or deleted.
 *
 * @property array<string, mixed>|null $snapshot
 */
class EmployeeProgression extends Model
{
    use BelongsToTenant;

    public const TYPES = ['hired', 'confirmed', 'updated', 'resigned', 'withdrawn', 'rehired', 'unconfirmed'];

    /**
     * Ids of this person's Confirmed rows taken back by Undo confirmation: the next
     * confirmed/unconfirmed row after each is an 'unconfirmed' one.
     *
     * @return list<int>
     */
    public static function takenBackIds(int $employeeId): array
    {
        $rows = self::where('employee_id', $employeeId)->whereIn('type', ['confirmed', 'unconfirmed'])->orderBy('id')->get(['id', 'type'])->values();

        return $rows->filter(fn ($r, $i) => $r->type === 'confirmed' && ($rows[$i + 1]->type ?? null) === 'unconfirmed')->pluck('id')->values()->all();
    }

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'effective_on' => 'date',
            'snapshot' => 'array',
            'changed_fields' => 'array',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'recorded_by_employee_id');
    }
}
