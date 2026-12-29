<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * HR marked this person as having had no other pay in this year (first job), so the PCB
 * reminder (PcbMissingPay) no longer lists them. Never read by any tax figure.
 */
class PayrollPcbClear extends Model
{
    use BelongsToTenant;

    /** @var list<string> */
    protected $fillable = ['employee_id', 'year', 'cleared_by_id'];

    protected function casts(): array
    {
        return ['year' => 'integer'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
