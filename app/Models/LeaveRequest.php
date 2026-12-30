<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\LeaveLedger;
use App\Support\WorkWeek;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property string $status draft, submitted, verified, approved, rejected or cancelled
 * @property Carbon $date_from
 * @property Carbon $date_to
 * @property int|null $verified_by_id
 * @property int|null $filed_by_id
 * @property Carbon|null $verified_at
 * @property Carbon|null $approved_at
 * @property int|null $part_of_id
 * @property list<array{0: int, 1: int|null, 2: float}>|null $charged
 */
class LeaveRequest extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date_from' => 'date', 'date_to' => 'date', 'days' => 'float',
            'verified_at' => 'datetime', 'approved_at' => 'datetime', 'rejected_at' => 'datetime',
            'paid_at' => 'datetime', 'charged' => 'array',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** The immediate superior who verified this request (step 1 of the approval gate). */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'verified_by_id');
    }

    /** Management who gave final approval (step 2). */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'approved_by_id');
    }

    /** Whoever declined the request (superior at step 1, or management at step 2). */
    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'rejected_by_id');
    }

    /**
     * The request this row was split off at approval (a later paid or unpaid stretch of it).
     *
     * @return BelongsTo<LeaveRequest, $this>
     */
    public function partOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'part_of_id');
    }

    /**
     * The later stretches an approval split off this request, in date order.
     *
     * @return HasMany<LeaveRequest, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(self::class, 'part_of_id')->orderBy('date_from');
    }

    /**
     * The request with the parts its approval split off, in date order: what the person
     * applied for as one request.
     *
     * @return Collection<int, self>
     */
    public function wholeRequest(): Collection
    {
        return collect([$this])->concat($this->parts)->sortBy(fn (self $r) => $r->date_from->toDateString())->values();
    }

    /** Last day of the whole request, its parts included. */
    public function wholeDateTo(): Carbon
    {
        return $this->wholeRequest()->max(fn (self $r) => $r->date_to) ?? $this->date_to;
    }

    /**
     * The approved row of this request (itself or a split-off part) that a finalized payroll
     * run already deducted, if any: such leave cannot be cancelled by the applicant.
     */
    public function paidPart(): ?self
    {
        return collect([$this, ...$this->parts])->first(fn (self $r) => $r->status === 'approved' && $r->paid_at !== null);
    }

    /**
     * Why a request with a part already in a payslip cannot be cancelled, naming the payslip
     * month (the run that deducted it, else the month it was marked paid). Called on the
     * paid row itself.
     *
     * @return array{en: string, ms: string}
     */
    public function paidPayslipMessage(): array
    {
        $run = Payslip::with('payrollRun')->where('employee_id', $this->employee_id)->get()
            ->first(fn (Payslip $p) => in_array($this->id, $p->unpaid_leave_request_ids ?? [], true))?->payrollRun;
        $month = $run && preg_match('/^\d{4}-\d{2}/', (string) $run->period)
            ? Carbon::createFromFormat('Y-m-d', substr((string) $run->period, 0, 7).'-01')
            : $this->paid_at;
        $months = ['Januari', 'Februari', 'Mac', 'April', 'Mei', 'Jun', 'Julai', 'Ogos', 'September', 'Oktober', 'November', 'Disember'];

        return [
            'en' => 'Part of this leave is already in the '.$month->format('F Y').' payslip, so it cannot be cancelled here. Ask HR.',
            'ms' => 'Sebahagian cuti ini sudah masuk slip gaji '.$months[$month->month - 1].' '.$month->year.', jadi ia tidak boleh dibatalkan di sini. Sila hubungi HR.',
        ];
    }

    /** Days of the whole request, its parts included. */
    public function wholeDays(): float
    {
        return (float) $this->wholeRequest()->sum(fn (self $r) => (float) $r->days);
    }

    /**
     * How an approved request was charged, one line per part: "29 Dec: Annual 2026.
     * 30–31 Dec: Unpaid. 1–5 Jan: Annual 2027". Empty while nothing is charged yet.
     */
    public function chargedDayList(string $lang): string
    {
        $ms = $lang === 'ms';

        return $this->wholeRequest()->filter(fn (self $r) => $r->status === $this->status)->map(function (self $r) use ($ms, $lang) {
            // From its first to its last charged date: a part can start on a weekend.
            $dates = array_keys(LeaveLedger::fractionsOf($r));
            $range = $dates === []
                ? LeaveLedger::rangeText($r->date_from, $r->date_to, $lang)
                : LeaveLedger::rangeText(Carbon::parse($dates[0]), Carbon::parse(end($dates)), $lang);
            $entries = $r->charged;
            if ($entries === null && $r->leaveType && ! $r->leaveType->is_hr_granted_only) {
                // Approved before charges were recorded: it came off the 2026 balance.
                $balanceType = LeaveLedger::balanceTypeOf($r->leaveType);
                $entries = $balanceType ? [[$balanceType->id, LeaveLedger::LEGACY_YEAR, (float) $r->days]] : [];
            }
            $years = collect($entries ?? [])->pluck(1)->filter()->unique()->sort()->values();
            $typeName = $entries ? (LeaveType::find($entries[0][0])->name ?? $r->leaveType->name ?? '') : ($r->leaveType->name ?? '');
            $name = $ms ? LeaveType::malayName($typeName) : LeaveType::bareName($typeName);

            return $range.': '.$name.($years->isNotEmpty() ? ' '.$years->implode(', ') : '');
        })->implode('. ');
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** True when this request covers only half a day (morning or afternoon). */
    public function isHalfDay(): bool
    {
        return $this->half_day_period !== null;
    }

    /**
     * Working days between $from and $to inclusive, per the tenant's work week: a listed
     * work day costs 1, the TOT Saturday (Unijaya's first-Saturday half day) 0.5, and days
     * off and the tenant's public holidays cost nothing. With $calendarDays (maternity),
     * every day in the range costs 1, weekends and public holidays included.
     */
    public static function countDays(Carbon $from, Carbon $to, bool $calendarDays = false): float
    {
        if ($calendarDays) {
            return (float) ($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
        }

        return (float) array_sum(self::dayFractions($from, $to));
    }

    /**
     * What a whole-day leave costs on each date from $from to $to, listing only the dates
     * that cost something: 1.0 on a work day, 0.5 on a half day. Days off and the tenant's
     * public holidays are left out. The leave form previews from this map, so the browser
     * and countDays() can never disagree.
     *
     * @return array<string, float> Y-m-d => fraction
     */
    public static function dayFractions(Carbon $from, Carbon $to): array
    {
        $holidays = PublicHoliday::whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->pluck('date')
            ->map(fn (Carbon $d) => $d->toDateString())
            ->flip();

        $workWeek = WorkWeek::for();

        $fractions = [];
        for ($date = $from->copy(); $date->lte($to); $date->addDay()) {
            $fraction = $holidays->has($date->toDateString()) ? 0.0 : $workWeek->dayFraction($date);
            if ($fraction > 0) {
                $fractions[$date->toDateString()] = $fraction;
            }
        }

        return $fractions;
    }
}
