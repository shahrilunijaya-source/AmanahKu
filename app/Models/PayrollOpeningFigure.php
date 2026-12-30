<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\Payroll\LifecycleNotices;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Payroll Figures Take On" — what a previous employer or previous payroll system
 * already paid an employee earlier in a calendar year. Up to two rows per tenant/
 * employee/year, one of each `kind`: 'tp3' (a previous employer, profile > Experience)
 * and 'takeon' (this company before AmanahKu, Transaction > Take On). Without this,
 * anyone who joins mid-year (or any company switching to this app mid-year) gets a
 * wrong PCB for the rest of the year and a wrong EA form, because PcbYearToDate has
 * no way to see pay that happened outside this app.
 *
 * Most of this table is LHDN's Form TP3 in database form. `previous_employer` and
 * `previous_employer_tin` are TP3 section A; `optional_deductions` is section D's ∑LP.
 * `socso` and `eis` are NOT on Form TP3 — they come from the client's previous HRMS
 * take-on screen and are held only for the year-end EA form and HR reconciliation.
 *
 * Feeds PcbYearToDate → PcbCalculator (the LHDN P formula): gross, epf, pcb_paid,
 * zakat_paid, additional_gross, additional_epf, optional_deductions.
 * Record-keeping only, NEVER wired into the tax maths: socso, eis, previous_employer,
 * previous_employer_tin, exempt_allowances (see its own ponytail comment below).
 *
 * The same row is also Worksy's "Payroll Figures Take On": what THIS company already
 * paid before it moved its payroll here, one year-to-date figure per Form EA line.
 * Lines without a column of their own sit in `ea_lines` (EA_AMOUNTS, EA_TEXT).
 * A take-on row is this company's own pay and is counted on its EA form; a TP3 row is
 * not (see isTakeOn()). PCB counts both.
 *
 * `medical_claimed` is not pay at all: medical claims the old system already paid this
 * year, counted only against the yearly medical claim cap (Employee::medicalClaimedIn()).
 *
 * @property array<string, string|float|int>|null $ea_lines
 */
class PayrollOpeningFigure extends Model
{
    use BelongsToTenant;

    public const string TP3 = 'tp3';

    public const string TAKEON = 'takeon';

    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'year',
        'kind',
        'gross',
        'epf',
        'pcb_paid',
        'zakat_paid',
        'additional_gross',
        'additional_epf',
        'socso',
        'eis',
        'previous_employer',
        'previous_employer_tin',
        'optional_deductions',
        'exempt_allowances',
        'medical_claimed',
        'ea_lines',
    ];

    /**
     * Form EA amount lines held in `ea_lines`, by box. Taxable pay: b1c to b1f. The
     * rest are for the EA form and the statutory YTD only (employer_* and skbbk).
     *
     * @var list<string>
     */
    public const array EA_AMOUNTS = ['b1c', 'b1d', 'b1e', 'b1f', 'b2', 'b3', 'b4', 'b5', 'b6', 'c1', 'c2',
        'd2', 'd4', 'd5b', 'd6', 'f2', 'f3', 'f4', 'employer_epf', 'employer_socso', 'employer_eis', 'hrdf', 'skbbk'];

    /**
     * Free-text notes Form EA prints beside some lines, held in `ea_lines`.
     *
     * @var list<string>
     */
    public const array EA_TEXT = ['b1c_details', 'b1f_from', 'b1f_to', 'b2_type_a', 'b2_type_b', 'b3_details', 'b4_address'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'gross' => 'float',
            'epf' => 'float',
            'pcb_paid' => 'float',
            'zakat_paid' => 'float',
            'additional_gross' => 'float',
            'additional_epf' => 'float',
            'socso' => 'float',
            'eis' => 'float',
            'optional_deductions' => 'float',
            // ponytail: exempt_allowances (TP3 section C2) is recorded for the EA form
            // only. It is not wired into PcbYearToDate/PcbCalculator because our own
            // monthly pay items have no exempt/non-exempt flag yet — applying it just to
            // opening figures while current-year pay is always treated as taxable would
            // be inconsistent. Wire it in once the pay-item catalogue can mark items exempt.
            'exempt_allowances' => 'float',
            'medical_claimed' => 'float',
            'ea_lines' => 'array',
        ];
    }

    /** One amount from `ea_lines` (0 when it was never entered). */
    public function line(string $box): float
    {
        return (float) ($this->ea_lines[$box] ?? 0);
    }

    /** A row saved without a kind gets the rule used before `kind` existed: a named previous employer is a TP3. */
    protected static function booted(): void
    {
        static::creating(function (self $row) {
            $row->kind ??= blank($row->previous_employer) ? self::TAKEON : self::TP3;
        });
        // PCB paid before AmanahKu decides whether a leaver still needs a CP22A (LifecycleNotices::onPcb).
        $notices = function (self $row) {
            $employee = Employee::withoutGlobalScopes()->find($row->employee_id);
            if ($employee !== null) {
                app(LifecycleNotices::class)->onOpeningFiguresChanged($employee, (int) $row->year);
            }
        };
        static::saved($notices);
        static::deleted($notices);
    }

    /** This company's own earlier pay (Worksy take-on) rather than a previous employer's Form TP3. */
    public function isTakeOn(): bool
    {
        return $this->kind === self::TAKEON;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
