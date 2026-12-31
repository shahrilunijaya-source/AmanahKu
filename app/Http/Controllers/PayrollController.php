<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\FixedTransaction;
use App\Models\IndividualTransaction;
use App\Models\LeaveRequest;
use App\Models\OffboardingCase;
use App\Models\OvertimeRequest;
use App\Models\PayrollAbsentDecision;
use App\Models\PayrollCp38Month;
use App\Models\PayrollItem;
use App\Models\PayrollOpeningFigure;
use App\Models\PayrollRun;
use App\Models\PayrollSubmission;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\SalaryStructure;
use App\Notifications\PayslipPublished;
use App\Services\FeatureManager;
use App\Services\Payroll\AbsentDays;
use App\Services\Payroll\EpfCalculator;
use App\Services\Payroll\ExemptionCap;
use App\Services\Payroll\HrdCorpLevy;
use App\Services\Payroll\LifecycleNotices;
use App\Services\Payroll\MinimumWage;
use App\Services\Payroll\PayrollCalculator;
use App\Services\Payroll\PayrollReadiness;
use App\Services\Payroll\PayslipComputation;
use App\Services\Payroll\PcbCalculator;
use App\Services\Payroll\PcbInputs;
use App\Services\Payroll\PcbYearToDate;
use App\Services\Payroll\Proration;
use App\Services\Payroll\StatutoryCalendar;
use App\Services\Payroll\TakeOnImport;
use App\Support\ClaimPayroll;
use App\Support\CsvImport;
use App\Support\StatutoryOptions;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PayrollController extends Controller
{
    /**
     * Payroll Item codes a Fixed Transaction or Individual Transaction must never target —
     * each already has its own automatic source (basic salary from the salary structure,
     * overtime from approved OvertimeRequests, unpaid-leave from approved unpaid
     * LeaveRequests, claim reimbursement from approved claims). Allowing a Fixed or
     * Individual Transaction against one of these would double up or fight with that
     * automatic line.
     */
    private const FT_FORBIDDEN_ITEM_CODES = ['basic-salary', 'overtime', 'unpaid-leave-deduction', 'claim-reimbursement'];

    /** Which run pays a Fixed or Individual Transaction, as in Worksy: Month End (default) or Mid Month. */
    private const TRANSACTION_CYCLES = ['month_end', 'mid_month'];

    public function __construct(
        private readonly PayrollCalculator $calculator,
        private readonly PcbCalculator $pcb,
        private readonly EpfCalculator $epf,
        private readonly PcbYearToDate $pcbYtd,
        private readonly StatutoryCalendar $calendar,
        private readonly LifecycleNotices $notices,
    ) {}

    // ── Salary structures ─────────────────────────────────────────

    public function storeSalary(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();

        $validator = validator($request->all(), [
            'employee_id' => ['required', Rule::exists('employees', 'id')->where('tenant_id', $tid)],
            'effective_from' => ['nullable', 'date'],
            'bank_name' => ['nullable', 'string', 'max:60'],
            'bank_account_no' => ['nullable', 'string', 'max:40'],
            // Worksy Bank & Statutory tab fields (profile). Reference only; no calculation reads them.
            'bank_holder_name' => ['nullable', 'string', 'max:160'],
            'tax_resident' => ['nullable', 'boolean'],
            'tax_category' => ['nullable', Rule::in(array_keys(StatutoryOptions::TAX_CATEGORIES))],
            'employee_tax_status' => ['nullable', Rule::in(array_keys(StatutoryOptions::EMPLOYEE_TAX_STATUS))],
            'child_relief' => ['nullable', 'array'],
            'child_relief.*' => ['array'],
            'child_relief.*.*' => ['nullable', 'integer', 'min:0', 'max:20'],
            'epf_scheme' => ['nullable', Rule::in(array_keys(StatutoryOptions::EPF_SCHEMES))],
            'socso_category' => ['nullable', Rule::in(array_keys(StatutoryOptions::SOCSO_CATEGORIES))],
            'socso_exempt' => ['boolean'],
            'hrdf_exempt' => ['boolean'],
            'epf_no' => ['nullable', 'string', 'max:40'],
            'socso_no' => ['nullable', 'string', 'max:40'],
            'nationality' => ['nullable', Rule::in(['citizen', 'pr', 'foreign'])],
            // Worksy's EPF setup: Custom takes its own rates, Statutory can add extra on top.
            'epf_employee_rate_override' => ['nullable', 'required_if:epf_scheme,custom', 'numeric', 'min:0', 'max:100'],
            'epf_employer_rate_override' => ['nullable', 'required_if:epf_scheme,custom', 'numeric', 'min:0', 'max:100'],
            'epf_additional_by' => ['nullable', Rule::in(array_keys(StatutoryOptions::EPF_ADDITIONAL_BY))],
            'epf_additional_employee' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'epf_additional_employer' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            // epf_opt_in_60plus is not on this form, so a save never blanks it.
            'tax_no' => ['nullable', 'string', 'max:40'],
            'spouse_working' => ['boolean'],
            'children_relief_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'disabled_self' => ['boolean'],
            'disabled_spouse' => ['boolean'],
            'zakat_monthly' => ['nullable', 'numeric', 'min:0'],
            'zakat_authority' => ['nullable', Rule::in(array_keys(StatutoryOptions::ZAKAT_AUTHORITIES))],
            'skbbk_opt_in' => ['boolean'],
        ]);
        if ($validator->fails()) {
            // Flashed so the profile's Bank & Statutory modal reopens with the errors (payroll screen ignores it).
            session()->flash('form', 'bank');
            throw new ValidationException($validator);
        }
        $data = $validator->validated();
        // Only the fields the form sent are written (a missing one keeps what is stored), so a form that
        // leaves a field out, or a viewer who cannot see it, never clears it. Checkboxes arrive as a hidden 0
        // beside the box, so "unticked" is still a field that was sent. A first save fills the rest with defaults.
        $values = $request->has('effective_from') ? ['effective_from' => $data['effective_from'] ?? now()->toDateString()] : [];
        foreach (['bank_holder_name', 'bank_account_no', 'epf_no', 'socso_no', 'tax_no', 'tax_category', 'employee_tax_status', 'socso_category', 'zakat_authority'] as $key) {
            if ($request->has($key)) {
                $values[$key] = $data[$key] ?? null;
            }
        }
        if ($request->has('bank_name')) {
            // A legacy name like "MBB" saves as its list name, so it gets a bank code. "Other" has no code.
            $bank = StatutoryOptions::bankFor($data['bank_name'] ?? null);
            $values['bank_name'] = $bank ?? $data['bank_name'] ?? null;
            $values['bank_code'] = $bank !== null ? StatutoryOptions::BANK_CODES[$bank] : null;
        }
        if ($request->has('nationality')) {
            // The payroll citizenship status (citizen, PR, foreign), not the country in Personal.
            $values['nationality'] = $data['nationality'] ?? 'citizen';
        }
        foreach (['children_relief_count' => 0, 'zakat_monthly' => 0] as $key => $fallback) {
            if ($request->has($key)) {
                $values[$key] = $data[$key] ?? $fallback;
            }
        }
        foreach (['spouse_working', 'disabled_self', 'disabled_spouse', 'skbbk_opt_in', 'socso_exempt', 'hrdf_exempt', 'tax_resident'] as $key) {
            if ($request->has($key)) {
                $values[$key] = $request->boolean($key);
            }
        }
        if ($request->has('child_relief')) {
            $values['child_relief_breakdown'] = self::childRelief($data['child_relief'] ?? null);
        }
        if ($request->has('epf_scheme')) {
            $isCustomEpf = ($data['epf_scheme'] ?? null) === 'custom';
            $hasAdditionalEpf = ! $isCustomEpf && ($data['epf_scheme'] ?? null) !== 'exempt';
            $values += [
                'epf_scheme' => $data['epf_scheme'] ?? null,
                // Only the fields the chosen scheme uses are kept, so a custom rate can't
                // linger after switching back to statutory (or the other way round).
                'epf_employee_rate_override' => $isCustomEpf ? $data['epf_employee_rate_override'] : null,
                'epf_employer_rate_override' => $isCustomEpf ? $data['epf_employer_rate_override'] : null,
                'epf_additional_by' => $hasAdditionalEpf ? ($data['epf_additional_by'] ?? 'percentage') : null,
                'epf_additional_employee' => $hasAdditionalEpf ? ($data['epf_additional_employee'] ?? null) : null,
                'epf_additional_employer' => $hasAdditionalEpf ? ($data['epf_additional_employer'] ?? null) : null,
            ];
        }
        $firstSave = ! SalaryStructure::where('tenant_id', $tid)->where('employee_id', $data['employee_id'])->exists();

        // 'allowances' is deliberately no longer written here: Fixed Transactions are the single source for
        // recurring earnings. marital_status/nric live on the Employee record (reconcile migration 2026_08_25_200300).
        SalaryStructure::updateOrCreate(
            ['tenant_id' => $tid, 'employee_id' => $data['employee_id']],
            $firstSave ? $values + [
                'effective_from' => now()->toDateString(), 'nationality' => 'citizen', 'children_relief_count' => 0, 'zakat_monthly' => 0, 'tax_resident' => true,
                'spouse_working' => false, 'disabled_self' => false, 'disabled_spouse' => false, 'skbbk_opt_in' => false,
                'socso_exempt' => false, 'hrdf_exempt' => false,
            ] : $values,
        );

        $employee = Employee::find($data['employee_id']);
        $name = $employee?->name;
        AuditLog::record('Updated salary structure', $name);

        // Spec F4: the Minimum Wages Order floor is a warning, never a block — interns and
        // apprentices are outside it, and HR is the one who knows which this is.
        $basic = (float) ($employee->salary ?? 0);
        $warn = MinimumWage::below($basic)
            ? 'Basic pay RM'.number_format($basic, 2).' is below the RM1,700 monthly minimum (Minimum Wages Order 2024, from '.MinimumWage::EFFECTIVE.'). Check the employment type: the floor does not apply to interns or apprentices.'
            : null;

        $back = back()->with('ok', 'Salary structure saved for '.$name.'.');

        return $warn !== null ? $back->with('warn', $warn) : $back;
    }

    // ── Opening figures (mid-year "take on") ───────────────────────

    /**
     * What a previous employer/system already paid an employee earlier in a calendar
     * year — see PayrollOpeningFigure. Without this a mid-year joiner (or a company
     * switching to this app mid-year) gets a wrong PCB and a wrong EA form for the
     * rest of that year.
     */
    /**
     * Normalise the child-relief grid to every LHDN category × {100, 50} as ints, or null when nothing was sent.
     *
     * @param  array<string, array<int, mixed>>|null  $grid
     * @return array<string, array{100: int, 50: int}>|null
     */
    private static function childRelief(?array $grid): ?array
    {
        if ($grid === null) {
            return null;
        }
        $out = [];
        foreach (array_keys(StatutoryOptions::CHILD_RELIEF_CATEGORIES) as $cat) {
            $out[$cat] = ['100' => (int) ($grid[$cat][100] ?? 0), '50' => (int) ($grid[$cat][50] ?? 0)];
        }

        return $out;
    }

    public function storeOpening(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'employee_id' => ['required', Rule::exists('employees', 'id')->where('tenant_id', $tid)],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'kind' => ['nullable', Rule::in([PayrollOpeningFigure::TP3, PayrollOpeningFigure::TAKEON])],
            'gross' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'epf' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'pcb_paid' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'zakat_paid' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'additional_gross' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'additional_epf' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'socso' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'eis' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'optional_deductions' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'exempt_allowances' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'medical_claimed' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'previous_employer' => ['nullable', 'string', 'max:120'],
            'previous_employer_tin' => ['nullable', 'string', 'max:40'],
            'ea' => ['nullable', 'array:'.implode(',', [...PayrollOpeningFigure::EA_AMOUNTS, ...PayrollOpeningFigure::EA_TEXT])],
            ...array_fill_keys(array_map(fn ($k) => 'ea.'.$k, PayrollOpeningFigure::EA_AMOUNTS), ['nullable', 'numeric', 'min:0', 'max:100000000']),
            ...array_fill_keys(array_map(fn ($k) => 'ea.'.$k, PayrollOpeningFigure::EA_TEXT), ['nullable', 'string', 'max:200']),
        ]);

        // The profile's TP3 form sends kind=tp3 and the Take On tab kind=takeon, so each edits
        // its own row. Without a kind, the old rule decides: a named previous employer is a TP3.
        // Only the fields the form sent are written.
        $kind = $data['kind'] ?? (blank($data['previous_employer'] ?? null) ? PayrollOpeningFigure::TAKEON : PayrollOpeningFigure::TP3);
        $row = PayrollOpeningFigure::firstOrNew(['tenant_id' => $tid, 'employee_id' => $data['employee_id'], 'year' => $data['year'], 'kind' => $kind]);
        foreach (['gross', 'epf', 'pcb_paid', 'zakat_paid', 'additional_gross', 'additional_epf', 'socso', 'eis', 'optional_deductions', 'exempt_allowances', 'medical_claimed'] as $f) {
            if (array_key_exists($f, $data)) {
                $row->{$f} = $data[$f] ?? 0;
            }
        }
        foreach (['previous_employer', 'previous_employer_tin'] as $f) {
            if (array_key_exists($f, $data)) {
                $row->{$f} = $data[$f];
            }
        }
        if (array_key_exists('ea', $data)) {
            $lines = array_merge($row->ea_lines ?? [], $data['ea'] ?? []);
            $row->ea_lines = array_filter($lines, fn ($v) => $v !== null && $v !== '' && (! is_numeric($v) || (float) $v != 0));
        }
        if (($twin = $this->openingTwin($tid, (int) $data['employee_id'], (int) $data['year'], $kind, (float) $row->gross, (float) $row->epf, (float) $row->pcb_paid)) !== null) {
            throw ValidationException::withMessages(['gross' => $twin]);
        }
        $row->save();

        $name = Employee::find($data['employee_id'])?->name;
        AuditLog::record('Updated payroll opening figures', $name.' · '.$data['year'].' · '.($kind === PayrollOpeningFigure::TP3 ? 'TP3' : 'take-on'));

        return back()->with('ok', 'Opening figures saved for '.$name.' ('.$data['year'].').');
    }

    /**
     * Take On in bulk: HR uploads the Summary tab of their own salary listing instead of
     * keying each person in (see TakeOnImport for how its columns map). All or nothing:
     * one bad row saves no one. It writes the take-on row only, and only the fields the
     * listing carries, so EA lines it has no column for stay as they were.
     */
    /**
     * Step 1 of the salary listing import: read the file into rows for HR to review on the
     * Take On screen (pick a staff member for a name that did not match, fix a cell marked
     * wrong). Nothing is saved here.
     */
    public function previewOpening(Request $request, TakeOnImport $import): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $employees = Employee::orderBy('name')->get(['id', 'name', 'staff_id', 'status']);
        ['rows' => $rows, 'error' => $error] = $import->rows($request->file('file'), $employees);
        if ($error === null && $rows === []) {
            $error = 'No staff rows found. Is it the Summary tab, with the staff name in the first column?';
        }
        if ($error !== null) {
            throw ValidationException::withMessages(['file' => $error]);
        }

        return response()->json([
            'rows' => $rows,
            'staff' => $employees->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->name, 'staff_id' => $e->staff_id, 'current' => $e->status !== 'resigned'])->values(),
        ]);
    }

    /**
     * Step 2: save the reviewed rows. Rows left on Skip (no employee_id) are not imported.
     * Everything is checked again here; any problem saves nothing and comes back per row
     * and field, so the review screen can mark the exact cell.
     */
    public function importOpening(Request $request, TakeOnImport $import): JsonResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'rows' => ['required', 'array', 'max:'.CsvImport::ROW_CAP],
            'rows.*.line' => ['required', 'integer'],
            'rows.*.employee_id' => ['nullable', 'integer'],
            'rows.*.values' => ['required', 'array'],
        ]);

        $picked = array_values(array_filter($data['rows'], fn ($r) => ($r['employee_id'] ?? null) !== null));
        if ($picked === []) {
            throw ValidationException::withMessages(['rows' => 'Pick a staff member for at least one row.']);
        }

        $employees = Employee::whereIn('id', array_column($picked, 'employee_id'))->get(['id', 'name', 'status']);
        $problems = [];
        foreach ($picked as $r) {
            $rowProblems = $import->problems($r['values']);
            if (! $employees->contains('id', $r['employee_id'])) {
                $rowProblems['employee_id'] = 'Not a staff member here.';
            }
            if ($rowProblems !== []) {
                $problems[$r['line']] = $rowProblems;
            }
        }
        if ($problems !== []) {
            return response()->json(['message' => 'Nothing was imported. Fix the cells marked in red.', 'problems' => $problems], 422);
        }

        $figures = $import->figures(array_map(fn ($r) => ['employee_id' => (int) $r['employee_id'], 'values' => $r['values']], $picked));
        foreach ($picked as $r) {
            $c = $figures[(int) $r['employee_id']]['columns'] ?? [];
            $twin = $this->openingTwin($tid, (int) $r['employee_id'], (int) $data['year'], PayrollOpeningFigure::TAKEON, (float) ($c['gross'] ?? 0), (float) ($c['epf'] ?? 0), (float) ($c['pcb_paid'] ?? 0));
            if ($twin !== null) {
                $problems[$r['line']] = ['employee_id' => $twin];
            }
        }
        if ($problems !== []) {
            return response()->json(['message' => 'Nothing was imported. Fix the cells marked in red.', 'problems' => $problems], 422);
        }
        DB::transaction(function () use ($figures, $tid, $data) {
            foreach ($figures as $employeeId => ['columns' => $columns, 'ea' => $ea]) {
                // The take-on row only: a previous employer's TP3 is a row of its own and stays as it is.
                $row = PayrollOpeningFigure::firstOrNew(['tenant_id' => $tid, 'employee_id' => $employeeId, 'year' => $data['year'], 'kind' => PayrollOpeningFigure::TAKEON]);
                $row->fill($columns);
                // A zero from the listing clears the line, the same way a blank does on the form.
                $row->ea_lines = array_filter(array_merge($row->ea_lines ?? [], $ea), fn ($v) => ! is_numeric($v) || (float) $v != 0);
                $row->save();
            }
        });
        AuditLog::record('Imported payroll take-on figures', count($figures).' staff · '.$data['year']);

        $msg = 'Take-on figures imported for '.count($figures).' staff ('.$data['year'].').';
        // Current staff with no row would get no take-on and a wrong PCB, so name them.
        $missing = Employee::where('status', '!=', 'resigned')->whereNotIn('id', array_keys($figures))->orderBy('name')->pluck('name');
        if ($missing->isNotEmpty()) {
            $msg .= ' Check these current staff, not imported: '.$missing->implode(', ').'.';
        }
        session()->flash('ok', $msg);

        return response()->json(['message' => $msg]);
    }

    /**
     * The same figures already sit in this person's other opening row for the year (gross,
     * EPF and PCB all equal, gross above zero): saving them again would make PCB count them
     * twice. Returns the message saying where they are, or null.
     */
    private function openingTwin(int $tid, int $employeeId, int $year, string $kind, float $gross, float $epf, float $pcb): ?string
    {
        $other = PayrollOpeningFigure::where('tenant_id', $tid)->where('employee_id', $employeeId)->where('year', $year)
            ->where('kind', $kind === PayrollOpeningFigure::TP3 ? PayrollOpeningFigure::TAKEON : PayrollOpeningFigure::TP3)->first();
        $same = fn (float $a, float $b) => round($a, 2) === round($b, 2);
        if ($other === null || round($gross, 2) <= 0 || ! $same($gross, (float) $other->gross) || ! $same($epf, (float) $other->epf) || ! $same($pcb, (float) $other->pcb_paid)) {
            return null;
        }

        return $other->isTakeOn()
            ? "These figures are already in {$year} Payroll Figures Take On (Transaction > Take On). Do not enter the same figures twice. / Angka ini sudah ada dalam Angka Pembukaan Gaji {$year} (Transaksi > Angka Pembukaan Gaji). Jangan masukkan angka yang sama dua kali."
            : "These figures are already in the {$year} TP3 (profile > Experience). Do not enter the same figures twice. / Angka ini sudah ada dalam TP3 {$year} (profil > Pengalaman). Jangan masukkan angka yang sama dua kali.";
    }

    // ── Fixed Transactions (recurring per-employee pay/deduction lines) ────────────

    public function storeFixedTransaction(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();

        $data = $this->validateFixedTransaction($request, $tid);

        $tx = FixedTransaction::create($data + ['created_by_id' => Auth::id()]);

        $name = $tx->employee?->name;
        AuditLog::record('Added fixed transaction', $name.' · '.$tx->payrollItem?->name.' · RM '.number_format($tx->amount, 2));

        return $this->toFixedTab($tx->employee_id)->with('ok', 'Fixed transaction added for '.$name.'.');
    }

    public function updateFixedTransaction(Request $request, FixedTransaction $fixedTransaction): RedirectResponse
    {
        $this->authorizeAdmin($request);
        abort_unless($fixedTransaction->tenant_id === app(CurrentTenant::class)->id(), 403);

        $data = $this->validateFixedTransaction($request, $fixedTransaction->tenant_id, $fixedTransaction->employee_id);
        $fixedTransaction->update($data);

        AuditLog::record('Updated fixed transaction', $fixedTransaction->employee?->name.' · '.$fixedTransaction->payrollItem?->name);

        return $this->toFixedTab($fixedTransaction->employee_id)->with('ok', 'Fixed transaction updated for '.$fixedTransaction->employee?->name.'.');
    }

    /** Back to the Fixed Transaction tab with the same staff member still picked. */
    private function toFixedTab(int $employeeId): RedirectResponse
    {
        return redirect()->route('app.screen', ['screen' => 'payroll-transaction', 'tab' => 'fixed', 'emp' => $employeeId]);
    }

    /**
     * Ends a Fixed Transaction — sets end_period, never deletes the row, so any payslip
     * already generated from it stays explicable. Takes effect from the following run:
     * a period equal to or before end_period still matches scopeActiveDuring().
     */
    public function endFixedTransaction(Request $request, FixedTransaction $fixedTransaction): RedirectResponse
    {
        $this->authorizeAdmin($request);
        abort_unless($fixedTransaction->tenant_id === app(CurrentTenant::class)->id(), 403);

        $data = $request->validate([
            'end_period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        $fixedTransaction->update(['end_period' => $data['end_period']]);
        AuditLog::record('Ended fixed transaction', $fixedTransaction->employee?->name.' · '.$fixedTransaction->payrollItem?->name.' · last period '.$data['end_period']);

        return $this->toFixedTab($fixedTransaction->employee_id)->with('ok', 'Fixed transaction ended after '.$data['end_period'].'.');
    }

    /**
     * @return array{employee_id: int, payroll_item_id: int, amount: float, start_period: string, end_period: ?string, last_amount: ?float, prorate: bool, remarks: ?string, consent_reference: ?string, payroll_cycle: string, last_payroll_cycle: ?string}
     */
    private function validateFixedTransaction(Request $request, int $tid, ?int $lockEmployeeId = null): array
    {
        $data = $request->validate([
            'employee_id' => $lockEmployeeId !== null
                ? ['prohibited']   // editing/ending never reassigns the employee
                : ['required', Rule::exists('employees', 'id')->where('tenant_id', $tid)],
            // Basic salary, overtime, unpaid-leave and claim reimbursement already have
            // their own automatic source — a Fixed Transaction must not double them up.
            'payroll_item_id' => [
                'required',
                Rule::exists('payroll_items', 'id')->where('tenant_id', $tid)->where('active', true)
                    ->whereNotIn('code', self::FT_FORBIDDEN_ITEM_CODES),
            ],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'start_period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'end_period' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', 'after_or_equal:start_period'],
            'last_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'prorate' => ['boolean'],
            'remarks' => ['nullable', 'string', 'max:255'],
            // EA s.24: a non-statutory deduction needs the employee's written consent —
            // this records where that consent is filed, not the consent itself.
            'consent_reference' => ['nullable', 'string', 'max:160'],
            'payroll_cycle' => ['nullable', Rule::in(self::TRANSACTION_CYCLES)],
            'last_payroll_cycle' => ['nullable', Rule::in(self::TRANSACTION_CYCLES)],
        ]);

        return [
            'employee_id' => $lockEmployeeId ?? $data['employee_id'],
            'payroll_item_id' => $data['payroll_item_id'],
            'amount' => $data['amount'],
            'start_period' => $data['start_period'],
            'end_period' => $data['end_period'] ?? null,
            'last_amount' => $data['last_amount'] ?? null,
            'prorate' => $request->boolean('prorate'),
            'remarks' => $data['remarks'] ?? null,
            'consent_reference' => $data['consent_reference'] ?? null,
            'payroll_cycle' => $data['payroll_cycle'] ?? 'month_end',
            // Only means something alongside a last-month amount.
            'last_payroll_cycle' => isset($data['last_amount']) ? ($data['last_payroll_cycle'] ?? null) : null,
        ];
    }

    // ── Individual Transactions (one-off per-employee pay/deduction lines) ─────────

    public function storeIndividualTransaction(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();

        $data = $this->validateIndividualTransaction($request, $tid);
        $this->assertPeriodEditable($tid, $data['period'], $data['for_bonus_run'], $data['payroll_cycle']);

        $tx = IndividualTransaction::create($data + ['created_by_id' => Auth::id()]);

        $name = $tx->employee?->name;
        AuditLog::record('Added individual transaction', $name.' · '.$tx->payrollItem?->name.' · '.$data['period'].' · RM '.number_format($tx->amount, 2));

        return back()->with('ok', 'Individual transaction added for '.$name.'.');
    }

    public function updateIndividualTransaction(Request $request, IndividualTransaction $individualTransaction): RedirectResponse
    {
        $this->authorizeAdmin($request);
        abort_unless($individualTransaction->tenant_id === app(CurrentTenant::class)->id(), 403);
        $this->assertPeriodEditable($individualTransaction->tenant_id, $individualTransaction->period, $individualTransaction->for_bonus_run, $individualTransaction->payroll_cycle);

        $data = $this->validateIndividualTransaction($request, $individualTransaction->tenant_id, $individualTransaction->employee_id, $individualTransaction->period);
        // Editing never moves a one-off between the monthly and the bonus run — the same
        // rule the employee and the period follow.
        unset($data['for_bonus_run']);
        if ($individualTransaction->for_bonus_run || ! $request->filled('payroll_cycle')) {
            unset($data['payroll_cycle']);
        } else {
            $this->assertPeriodEditable($individualTransaction->tenant_id, $individualTransaction->period, false, $data['payroll_cycle']);
        }
        $individualTransaction->update($data);

        AuditLog::record('Updated individual transaction', $individualTransaction->employee?->name.' · '.$individualTransaction->payrollItem?->name);

        return back()->with('ok', 'Individual transaction updated for '.$individualTransaction->employee?->name.'.');
    }

    public function destroyIndividualTransaction(Request $request, IndividualTransaction $individualTransaction): RedirectResponse
    {
        $this->authorizeAdmin($request);
        abort_unless($individualTransaction->tenant_id === app(CurrentTenant::class)->id(), 403);
        $this->assertPeriodEditable($individualTransaction->tenant_id, $individualTransaction->period, $individualTransaction->for_bonus_run, $individualTransaction->payroll_cycle);

        $name = $individualTransaction->employee?->name;
        $itemName = $individualTransaction->payrollItem?->name;
        $individualTransaction->delete();

        AuditLog::record('Deleted individual transaction', $name.' · '.$itemName);

        return back()->with('ok', 'Individual transaction deleted for '.$name.'.');
    }

    /**
     * @return array{employee_id: int, payroll_item_id: int, period: string, for_bonus_run: bool, payroll_cycle: string, amount: float, remarks: ?string}
     */
    private function validateIndividualTransaction(Request $request, int $tid, ?int $lockEmployeeId = null, ?string $lockPeriod = null): array
    {
        $data = $request->validate([
            'employee_id' => $lockEmployeeId !== null
                ? ['prohibited']   // editing never reassigns the employee — same as a Fixed Transaction
                : ['required', Rule::exists('employees', 'id')->where('tenant_id', $tid)],
            // Same forbidden list as a Fixed Transaction — basic salary, overtime,
            // unpaid-leave and claim reimbursement already have their own automatic source.
            'payroll_item_id' => [
                'required',
                Rule::exists('payroll_items', 'id')->where('tenant_id', $tid)->where('active', true)
                    ->whereNotIn('code', self::FT_FORBIDDEN_ITEM_CODES),
            ],
            'period' => $lockPeriod !== null
                ? ['prohibited']   // editing never moves a one-off to a different month
                : ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            // Spec F10: ticked means "pay this in the bonus run for the month", so the
            // monthly run leaves it alone.
            'for_bonus_run' => ['nullable', 'boolean'],
            'payroll_cycle' => ['nullable', Rule::in(self::TRANSACTION_CYCLES)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'remarks' => ['nullable', 'string', 'max:255'],
        ]);

        return [
            'employee_id' => $lockEmployeeId ?? $data['employee_id'],
            'payroll_item_id' => $data['payroll_item_id'],
            'period' => $lockPeriod ?? $data['period'],
            'for_bonus_run' => $request->boolean('for_bonus_run'),
            // A bonus-run one-off has no cycle of its own; it is paid in the bonus run.
            'payroll_cycle' => $request->boolean('for_bonus_run') ? 'month_end' : ($data['payroll_cycle'] ?? 'month_end'),
            'amount' => $data['amount'],
            'remarks' => $data['remarks'] ?? null,
        ];
    }

    /**
     * A period whose run has been finalized is locked — that payslip has been issued and
     * an Individual Transaction must not add, edit or delete anything against it. A
     * period with a draft run, or no run at all yet, is freely editable.
     */
    private function assertPeriodEditable(int $tid, string $period, bool $forBonus = false, string $cycle = 'month_end'): void
    {
        // Spec F10: the kinds are locked separately — a finalized monthly run must not
        // stop HR queuing a bonus for the same month, and vice versa. A mid-month one-off
        // is also locked once the mid-month run that paid it is finalized.
        $kinds = $forBonus ? ['bonus'] : ($cycle === 'mid_month' ? ['monthly', 'mid_month'] : ['monthly']);
        $finalized = PayrollRun::where('tenant_id', $tid)->where('period', $period)
            ->whereIn('kind', $kinds)
            ->where('status', 'finalized')->exists();
        abort_if($finalized, 422, 'Payroll for '.$period.' has already been finalized and can no longer be changed.');
    }

    /**
     * This employee's Individual Transactions queued for $period, resolved to
     * {item: PayrollItem, amount: float, remark: ?string} — the single read path
     * createRun() and updatePayslip() both use, so a one-off queued directly and one
     * added while editing a draft payslip are built from the exact same rows.
     *
     * Deliberately no generic @return annotation (Collection<int, array{...}>): a
     * nullable string key ('remark') in an array-shaped Collection generic here trips a
     * PHPStan/Larastan TValue-invariance false positive — confirmed unrelated to this
     * method's own logic by isolating it to a bare 3-key array{item: object, amount:
     * float, x: ?string} shape returned as a Collection<int, that-shape>, which fails
     * the exact same way regardless of construction method (filter+map chain, plain
     * foreach, an explicit @var cast). Swapping the nullable key for a non-nullable one
     * (e.g. int) makes it pass, isolating the trigger to nullability specifically. No
     * fix short of a baseline entry/ignore comment, which CLAUDE.md rules out for this
     * pass — see individualLineAttrs()/refreshVariableLines() below for the real shape.
     */
    private function individualTransactionLinesForPeriod(Employee $employee, string $period, bool $forBonus = false, ?string $cycle = null): Collection
    {
        $rows = IndividualTransaction::with('payrollItem')
            ->where('employee_id', $employee->id)
            ->forPeriod($period)
            ->forBonusRun($forBonus)
            ->when($cycle !== null, fn ($q) => $q->where('payroll_cycle', $cycle))
            ->get();

        $lines = [];
        foreach ($rows as $row) {
            $item = $row->payrollItem;
            if ($item === null) {
                continue;
            }
            $lines[] = ['item' => $item, 'amount' => (float) $row->amount, 'remark' => $row->remarks];
        }

        return new Collection($lines);
    }

    /**
     * Merge the posted tx_id[]/tx_item_id[]/tx_amount[]/tx_remark[] Individual
     * Transaction rows from a payslip edit into the individual_transactions table — the
     * unification point: editing a draft payslip writes into the same table a queued
     * one-off does, rather than staying a parallel mechanism.
     *
     * Deliberately id-aware, NOT delete-then-recreate: the edit form is a snapshot from
     * whenever the page was rendered, and between then and this save someone else (a
     * concurrent tab, another person, or the standalone Individual Transactions screen)
     * may have added a row this form never saw. $knownIds is every row id the form WAS
     * rendered with —
     *   - a posted row with a tx_id updates that existing row;
     *   - a posted row with a blank tx_id creates a new one;
     *   - a $knownIds id that no row came back for was removed by HR and is deleted;
     *   - any table row NOT in $knownIds is left completely alone — it didn't exist when
     *     the form was rendered, so this save has no opinion about it.
     * Every id in $knownIds/tx_id is re-scoped to this employee+period+tenant here rather
     * than trusted verbatim — a stale or tampered id belonging to someone else's row (or
     * a different period) is silently ignored, never acted on.
     *
     * @param  array<int, mixed>  $ids
     * @param  array<int, mixed>  $itemIds
     * @param  array<int, mixed>  $amounts
     * @param  array<int, mixed>  $remarks
     * @param  array<int, mixed>  $knownIds
     */
    private function syncIndividualTransactions(Employee $employee, string $period, array $ids, array $itemIds, array $amounts, array $remarks, array $knownIds, bool $forBonus = false): void
    {
        $knownIds = collect($knownIds)->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v) => (int) $v)->unique()->values()->all();

        // Re-derive from the DB rather than trusting the posted ids: a row that doesn't
        // actually belong to this employee/period/tenant is dropped here, so it can never
        // be updated or deleted by this form no matter what id was posted for it.
        $knownRows = IndividualTransaction::where('employee_id', $employee->id)
            ->forPeriod($period)
            ->forBonusRun($forBonus)
            ->whereIn('id', $knownIds)
            ->get()->keyBy('id');

        $touchedIds = [];

        foreach ($itemIds as $i => $itemId) {
            $rawId = $ids[$i] ?? null;
            $rowId = ($rawId !== null && $rawId !== '') ? (int) $rawId : null;
            $knownRow = $rowId !== null ? $knownRows->get($rowId) : null;

            if ($itemId === null || $itemId === '') {
                // Blank row. If it maps to a known row, HR cleared that line — leave it
                // untouched here and let it be picked up by the deletion pass below
                // (it's simply never added to $touchedIds).
                continue;
            }
            $amount = $amounts[$i] ?? null;
            if ($amount === null || $amount === '' || (float) $amount <= 0) {
                continue;
            }
            $remark = trim((string) ($remarks[$i] ?? ''));
            $attrs = [
                'payroll_item_id' => (int) $itemId,
                'amount' => round((float) $amount, 2),
                'remarks' => $remark !== '' ? $remark : null,
            ];

            if ($knownRow !== null) {
                $knownRow->update($attrs);
                $touchedIds[] = $knownRow->id;
            } else {
                // A blank tx_id, or an id this form didn't actually know about (ignored
                // above) — either way, a brand new row.
                $tx = IndividualTransaction::create($attrs + [
                    'employee_id' => $employee->id,
                    'period' => $period,
                    // A row added while editing a bonus payslip belongs to the bonus run,
                    // not to next month's monthly one.
                    'for_bonus_run' => $forBonus,
                    'created_by_id' => Auth::id(),
                ]);
                $touchedIds[] = $tx->id;
            }
        }

        $toDelete = $knownRows->keys()->diff($touchedIds);
        if ($toDelete->isNotEmpty()) {
            IndividualTransaction::whereIn('id', $toDelete)->delete();
        }
    }

    /**
     * This employee's Fixed Transactions active for $period, each resolved to this
     * month's amount: last_amount when the run period is exactly the transaction's
     * end_period (the client's HRMS lets the final month differ from every other month),
     * otherwise the standing amount — then, when prorate is on, multiplied by the
     * calendar-day proration factor. That factor is 1.0 for a full-month employee, so
     * applying it unconditionally is always safe.
     *
     * $cycle keeps only the lines paid in that cycle this month: the last-month amount
     * follows last_payroll_cycle when HR set one, every other month payroll_cycle.
     *
     * @return Collection<int, array{item: PayrollItem, amount: float, fixed_transaction_id: int, cycle: string}>
     */
    private function fixedTransactionLines(Employee $employee, string $period, ?string $cycle = null): Collection
    {
        return FixedTransaction::with('payrollItem')
            ->where('employee_id', $employee->id)
            ->activeDuring($period)
            ->get()
            ->filter(fn (FixedTransaction $ft) => $ft->payrollItem !== null)
            ->map(function (FixedTransaction $ft) use ($employee, $period) {
                $isLastMonth = $ft->end_period === $period && $ft->last_amount !== null;
                $amount = $isLastMonth ? $ft->last_amount : $ft->amount;

                if ($ft->prorate) {
                    $amount = round($amount * $this->prorationFactor($employee, $period), 2);
                }

                return [
                    'item' => $ft->payrollItem,
                    'amount' => $amount,
                    'fixed_transaction_id' => $ft->id,
                    'cycle' => $isLastMonth ? ($ft->last_payroll_cycle ?? $ft->payroll_cycle) : $ft->payroll_cycle,
                ];
            })
            ->filter(fn (array $line) => $cycle === null || $line['cycle'] === $cycle)
            ->values();
    }

    /**
     * Calendar-day proration for a Fixed Transaction with prorate on — confirmed with
     * the client: amount × days employed in the month ÷ days in that month, using the
     * REAL number of days in the month (28/29/30/31), not a fixed figure.
     *
     * Deliberately NOT the same basis as unpaid-leave/overtime proration elsewhere in
     * PayrollCalculator (Employment Act ordinary rate: a fixed 26 days/month, 8
     * hours/day) — two different divisors for two different rules is correct here. Do
     * not "simplify" this by unifying them with that one.
     *
     * Joining mid-month: Employee::joined_at. Leaving mid-month: the best available
     * signal is an in-progress or completed OffboardingCase whose last_day (a real,
     * HR-entered leaving date — see OffboardingService/ArchiveDepartedStaff) falls
     * inside this period. There is no other reliable leaving-date column today — an
     * employee archived without going through the offboarding flow (e.g. the manual
     * "Archive staff" action) has no such signal and is treated as employed the full
     * month here.
     */
    /**
     * First day of a "YYYY-MM" pay period.
     *
     * Carbon::createFromFormat('Y-m', ...) fills the missing day from TODAY, so on the
     * 31st a 30-day period parses as the 31st, overflows into the next month, and every
     * period window silently shifts forward — a run created on 31 August for June pulled
     * July's overtime. Always give the parser a day.
     */
    private function periodStart(string $period): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();
    }

    private function prorationFactor(Employee $employee, string $period): float
    {
        $d = $this->employedDays($employee, $period);

        return $d['in_month'] > 0 ? min(1.0, $d['employed'] / $d['in_month']) : 0.0;
    }

    /**
     * The basic a fresh run would give this employee: the employee record's salary, prorated
     * by calendar days (s.18A) for an incomplete month when the basic item prorates.
     *
     * @param  Collection<string, PayrollItem>  $catalog
     */
    private function generatedBasicFor(Employee $employee, string $period, Collection $catalog): float
    {
        $days = $this->employedDays($employee, $period);
        // A tenant with no seeded catalogue prorates by default (has() guards the read).
        $prorateBasic = ! $catalog->has('basic-salary') || (bool) $catalog->get('basic-salary')->prorate_on_incomplete_month;

        return $prorateBasic && $days['employed'] < $days['in_month']
            ? Proration::prorate((float) ($employee->salary ?? 0), $days['employed'], $days['in_month'])
            : (float) ($employee->salary ?? 0);
    }

    /**
     * Calendar days employed within the period (spec F3). Leaving date: the employee
     * record's last_working_day first, then an offboarding case's last_day.
     *
     * @return array{employed: int, in_month: int}
     */
    private function employedDays(Employee $employee, string $period): array
    {
        return Proration::days($period, $employee->joined_at, $this->lastWorkingDayFor($employee, $period));
    }

    /**
     * The day this employee stops being paid — the employment record's own last working
     * day, or an offboarding case's last day inside this period. Used both to prorate the
     * last month's wages and to decide whether a final pay run may be created.
     */
    private function lastWorkingDayFor(Employee $employee, string $period): ?Carbon
    {
        $periodStart = $this->periodStart($period);
        $periodEnd = $this->periodStart($period)->endOfMonth();
        $lastDay = $employee->last_working_day;
        if ($lastDay === null) {
            $raw = OffboardingCase::where('employee_id', $employee->id)
                ->whereIn('status', ['in_progress', 'completed'])
                ->whereBetween('last_day', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->orderByDesc('last_day')
                ->value('last_day');
            $lastDay = $raw !== null ? Carbon::parse($raw) : null;
        }

        return $lastDay;
    }

    // ── Overtime / unpaid-leave pull (approved requests → payslip) ─────────────────

    /**
     * OvertimeRequest ids already reserved by some OTHER payslip — never pulled twice
     * across concurrent or sequential runs, mirroring createRun()'s $usedClaimIds. Pass
     * the current payslip's own id (updatePayslip's recompute) so it doesn't compete
     * against its own prior pull.
     *
     * @return array<int, int>
     */
    private function usedOvertimeIds(?int $excludePayslipId): array
    {
        return Payslip::whereNotNull('overtime_request_ids')
            ->when($excludePayslipId, fn ($q) => $q->whereKeyNot($excludePayslipId))
            ->pluck('overtime_request_ids')->flatten()->filter()->unique()->all();
    }

    /** @return array<int, int> */
    private function usedUnpaidLeaveIds(?int $excludePayslipId): array
    {
        return Payslip::whereNotNull('unpaid_leave_request_ids')
            ->when($excludePayslipId, fn ($q) => $q->whereKeyNot($excludePayslipId))
            ->pluck('unpaid_leave_request_ids')->flatten()->filter()->unique()->all();
    }

    /**
     * Approved overtime for $employee whose ot_date falls inside $period, not yet paid
     * and not already reserved by another payslip. A public-holiday (3x) request and an
     * ordinary (1.5x) one are never worth the same per hour — see overtimeGroups(),
     * which splits these by rate before they reach PayrollCalculator.
     *
     * @return Collection<int, OvertimeRequest>
     */
    private function pullableOvertimeFor(Employee $employee, string $period, array $usedIds): Collection
    {
        $periodStart = $this->periodStart($period);
        $periodEnd = $this->periodStart($period)->endOfMonth();

        return OvertimeRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')->whereNull('paid_at')
            ->whereBetween('ot_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->whereNotIn('id', $usedIds)
            ->lockForUpdate()->get();
    }

    /**
     * Group approved overtime requests by their rate_multiplier — a public-holiday (3x)
     * request and an ordinary (1.5x) one must never be summed into one "equivalent
     * hours" figure (that flattening is exactly the ambiguity that let HR's raw-hours
     * override double-multiply an already-multiplied pulled figure). Each group carries
     * its own raw hours total, ready for PayrollCalculator to multiply exactly once.
     *
     * @param  Collection<int, OvertimeRequest>  $overtimeRequests
     * @return array<int, array{hours: float, multiplier: float}>
     */
    private function overtimeGroups(Collection $overtimeRequests): array
    {
        return $overtimeRequests
            ->groupBy(fn (OvertimeRequest $o) => (string) round((float) $o->rate_multiplier, 2))
            ->map(fn (Collection $group) => [
                'hours' => round($group->sum(fn (OvertimeRequest $o) => (float) $o->hours), 2),
                'multiplier' => round((float) $group->first()->rate_multiplier, 2),
            ])
            ->sortBy('multiplier')->values()->all();
    }

    /**
     * A staff member confirms they have seen their own issued payslip. Once only, own
     * slip only, published runs only, and only while the company has the acknowledgement
     * setting on. HR does not acknowledge on anyone's behalf.
     */
    public function acknowledgePayslip(Request $request, Payslip $payslip): RedirectResponse
    {
        $tid = app(CurrentTenant::class)->id();
        abort_unless($payslip->tenant_id === $tid, 403);
        $user = $request->user();
        $employee = $user ? Employee::where('tenant_id', $tid)->where('user_id', $user->id)->first() : null;
        abort_unless($employee && $payslip->employee_id === $employee->id, 403);
        // Spec F13: acknowledgement is opt-in per company. Off, there is nothing to sign.
        abort_unless(app(FeatureManager::class)->enabled(app(CurrentTenant::class)->get(), 'payroll.payslip_acknowledgement'), 422, 'Payslip acknowledgement is switched off for this company.');
        abort_unless($payslip->payrollRun?->isPublished(), 422);
        abort_if($payslip->acknowledged_at !== null, 422);

        $payslip->forceFill(['acknowledged_at' => now()])->save();
        AuditLog::record('Acknowledged payslip', $payslip->payrollRun->label);

        return redirect()->route('app.screen', ['screen' => 'payroll-my', 'payslip' => $payslip->id])->with('ok', 'Payslip acknowledged.');
    }

    /**
     * Approved unpaid leave for $employee overlapping $period, not yet paid and not
     * already reserved by another payslip. "Unpaid" is whichever LeaveType has is_unpaid
     * set (leave_types.is_unpaid) — never matched by name, which breaks the moment a
     * company renames the type or seeds it in Malay (see the 2026_08_25_210000 migration).
     *
     * Not period-scoped down to the day (a request spanning two payroll periods is pulled
     * whole into whichever run gets to it first, same as claims aren't day-scoped either)
     * — a multi-month unpaid leave request needs HR to split the days by hand across the
     * two runs via the override.
     *
     * @return Collection<int, LeaveRequest>
     */
    private function pullableUnpaidLeaveFor(Employee $employee, string $period, array $usedIds): Collection
    {
        $periodStart = $this->periodStart($period);
        $periodEnd = $this->periodStart($period)->endOfMonth();

        return LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')->whereNull('paid_at')
            ->whereHas('leaveType', fn ($q) => $q->where('is_unpaid', true))
            ->where('date_from', '<=', $periodEnd->toDateString())
            ->where('date_to', '>=', $periodStart->toDateString())
            ->whereNotIn('id', $usedIds)
            ->lockForUpdate()->get();
    }

    // ── Payroll run lifecycle ─────────────────────────────────────

    public function createRun(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            // Spec F10: 'final' is one named leaver's last pay; the other kinds cover
            // the whole company and take no employee_id.
            'kind' => ['nullable', Rule::in(PayrollRun::KINDS)],
            'employee_id' => [Rule::requiredIf(fn () => $request->input('kind') === 'final'), 'nullable', 'integer'],
            'payment_date' => ['nullable', 'date'],
            'pull_fixed' => ['nullable', 'boolean'],
            'pull_claims' => ['nullable', 'boolean'],
            'pull_overtime' => ['nullable', 'boolean'],
            'pull_unpaid' => ['nullable', 'boolean'],
            'pull_absent' => ['nullable', 'boolean'],
            // Pull Absent As Unpaid: the no-clock-in days HR ticked, per employee id.
            'absent_days' => ['nullable', 'array'],
            'absent_days.*' => ['array'],
            'absent_days.*.*' => ['date_format:Y-m-d'],
            'exclude_employee_ids' => ['nullable', 'array'],
            'exclude_employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $tid)],
            // Process Payroll wizard: when sent, the run covers only these people.
            'include_employee_ids' => ['nullable', 'array'],
            'include_employee_ids.*' => ['integer', Rule::exists('employees', 'id')->where('tenant_id', $tid)],
            'remarks' => ['nullable', 'string', 'max:1000'],
            // The pull preview's note per person per source (not absent days): pull_remarks[source][employee id]. HR only, never on the payslip.
            'pull_remarks' => ['nullable', 'array'],
            'pull_remarks.*' => ['array'],
            'pull_remarks.*.*' => ['nullable', 'string', 'max:200'],
            'mid_month_basis' => [Rule::requiredIf(fn () => $request->input('kind') === 'mid_month'), 'nullable', Rule::in(['cutoff', 'percentage'])],
            'mid_month_value' => ['nullable', 'integer', 'min:1', $request->input('mid_month_basis') === 'cutoff' ? 'max:28' : 'max:100'],
        ]);
        // A tick that was never sent counts as on, so a post without the ticks pulls everything as before.
        $pulls = collect(PayrollRun::PULL_SOURCES)->mapWithKeys(fn (string $s) => [$s => $request->boolean('pull_'.$s, true)])->all();
        $kind = $data['kind'] ?? 'monthly';
        // Unlike the other ticks, a missing absent tick is off: nothing is cut unless HR asked for it.
        if ($request->boolean('pull_absent', false) && in_array($kind, ['monthly', 'final'], true)) {
            $pulls['absent'] = true;
        }
        $absentPosted = ($pulls['absent'] ?? false) ? ($data['absent_days'] ?? []) : [];

        // Spec F10: a final pay run is for one leaver whose last working day falls inside
        // the period, and there is only ever one of them per person.
        $leaver = null;
        if ($kind === 'final') {
            $leaver = Employee::with('salaryStructure')->where('tenant_id', $tid)->find($data['employee_id'] ?? null);
            if ($leaver === null || $leaver->salaryStructure === null) {
                return back()->withErrors(['employee_id' => 'Choose an employee who has a salary structure.'])->withInput();
            }
            $lastDay = $this->lastWorkingDayFor($leaver, $data['period']);
            if ($lastDay === null || ! $lastDay->betweenIncluded($this->periodStart($data['period']), $this->periodStart($data['period'])->endOfMonth())) {
                return back()->withErrors(['employee_id' => $leaver->name.' has no last working day inside '.$data['period'].'. Record the leaving date first.'])->withInput();
            }
        }

        // Which runs may sit together. Checked here for a plain message, and again inside
        // the company lock below, where a run created at the same moment is visible.
        if (($conflict = $this->runConflict($tid, $kind, $data['period'], $leaver)) !== null) {
            return back()->withErrors([$conflict[0] => $conflict[1]])->withInput();
        }

        $excluded = array_map('intval', $data['exclude_employee_ids'] ?? []);
        // A final run is that one leaver and nobody else — they may already be marked
        // resigned, so the "currently employed" allowlist below would miss them.
        $employees = $this->runEmployees($tid, $kind, $data['period'], $leaver);
        if ($leaver === null) {
            // Everyone eligible but not picked in the wizard counts as excluded, so the
            // readiness gate below and the stored exclusions treat them exactly alike.
            if (($data['include_employee_ids'] ?? null) !== null) {
                $notIncluded = $employees->pluck('id')->diff(array_map('intval', $data['include_employee_ids']))->all();
                $excluded = array_values(array_unique([...$excluded, ...$notIncluded]));
            }
            $employees = $employees->whereNotIn('id', $excluded)->values();
        }

        // Spec F2 readiness gate: refuse while the employer or any included employee is
        // missing an identifier an agency upload needs. Exclusions are HR's explicit call
        // and are stored on the run. A bonus run only pays the people with a bonus queued,
        // so only those people's gaps can block it.
        $tenant = app(CurrentTenant::class)->get();
        $readiness = app(PayrollReadiness::class);
        $inThisRun = $employees->pluck('id')->all();
        $problems = array_map(fn (string $g) => 'Company: '.$g, $readiness->employerGaps($tenant));
        if ($leaver !== null) {
            // A leaver may already be marked resigned, which drops them out of the
            // "currently employed" rows below, so check them directly.
            $leaverGaps = $readiness->gapsFor($leaver)['blocking'];
            if ($leaverGaps !== []) {
                $problems[] = $leaver->name.': '.implode(', ', $leaverGaps);
            }
        } else {
            // With the wizard's explicit pick list, only the people actually in the run can
            // block it; the list page already shows HR who is left out (e.g. no salary structure).
            $onlyThisRun = $kind !== 'monthly' || ($data['include_employee_ids'] ?? null) !== null;
            foreach ($readiness->blockingRows($tenant, $excluded) as $row) {
                if ($onlyThisRun && ! in_array($row['employee']->id, $inThisRun, true)) {
                    continue;
                }
                $problems[] = $row['employee']->name.': '.implode(', ', $row['blocking']);
            }
        }
        $pullRemarks = collect($data['pull_remarks'] ?? [])
            ->map(fn (array $byEmployee) => array_filter(array_map(fn ($text) => trim((string) $text), $byEmployee), fn (string $text) => $text !== ''))
            ->filter()->all();
        if (array_diff(array_keys($pullRemarks), PayrollRun::PULL_SOURCES) !== []
            || collect($pullRemarks)->flatMap(fn (array $byEmployee) => array_keys($byEmployee))->contains(fn ($id) => ! in_array((int) $id, $inThisRun, true))) {
            return back()->withErrors(['pull_remarks' => 'A note was sent for someone who is not in this run. Nothing was created.'])->withInput();
        }
        if (array_diff(array_map('intval', array_keys($absentPosted)), $inThisRun) !== []) {
            return back()->withErrors(['absent_days' => 'Days without clock in were sent for someone who is not in this run. Nothing was created.'])->withInput();
        }
        if ($pulls['absent'] ?? false) {
            // Every listed day of everyone in this run needs HR's decision; the run cuts the Unpaid ones only.
            $absentCap = $leaver === null ? null : $this->lastWorkingDayFor($leaver, $data['period'])?->toDateString();
            [$undecided, $absentPosted] = $this->absentDecisions($employees, $data['period'], $absentCap);
            if ($undecided > 0) {
                return back()->withErrors(['absent_days' => $undecided.' '.($undecided === 1 ? 'day' : 'days').' without clock in still '.($undecided === 1 ? 'has' : 'have').' no decision (Unpaid or Paid). Nothing was created.'])->withInput();
            }
        }
        if ($problems !== []) {
            return back()->withErrors(['readiness' => 'Not ready to run payroll. '.implode(' · ', $problems)])->withInput();
        }

        if ($employees->isEmpty()) {
            return back()->withErrors(['period' => $kind === 'bonus'
                ? 'No bonus is queued for '.$data['period'].'. Tick "pay in the bonus run" on an individual transaction first.'
                : 'No employees have a salary structure yet. Add salary structures first.'])->withInput();
        }

        // Contribution category is assessed at the pay period's end.
        $periodEnd = $this->periodStart($data['period'])->endOfMonth();
        $missingDob = $employees->whereNull('date_of_birth')->count();

        $catalog = PayrollItem::where('tenant_id', $tid)->get()->keyBy('code');
        // Spec F7: one tenant-level rate for the whole run; per-employee eligibility below.
        $hrdfRate = HrdCorpLevy::rate((string) app(FeatureManager::class)->value($tenant, 'payroll.hrdf'));

        $overtimeWarnings = [];
        $absentRefused = [];
        // EA s.20: a leaver's wages are due on the day the contract ends, so that is the
        // pay date unless HR typed one in.
        $finalPayDate = $leaver === null ? null : $this->lastWorkingDayFor($leaver, $data['period'])?->toDateString();

        $run = DB::transaction(function () use ($tid, $data, $kind, $leaver, $finalPayDate, $employees, $periodEnd, $catalog, $pulls, $pullRemarks, $excluded, $hrdfRate, $absentPosted, &$overtimeWarnings, &$absentRefused) {
            // Two runs created at the same moment would both read the claims already taken
            // before either wrote a payslip, and pay the same claim twice. The company row
            // lock makes the second wait until the first has committed its payslips.
            ClaimPayroll::lockForTenant();
            // The same holds for which runs may exist together (one monthly run, mid month
            // first, one final run per leaver and not on top of the monthly): checked again here.
            if (($conflict = $this->runConflict($tid, $kind, $data['period'], $leaver)) !== null) {
                throw ValidationException::withMessages([$conflict[0] => $conflict[1]]);
            }
            // A final run created at the same moment may already hold a leaver this run picked.
            if (in_array($kind, ['monthly', 'mid_month'], true)) {
                $employees = $employees->whereNotIn('id', $this->finalRunPayslips($data['period'])->pluck('employee_id')->all())->values();
                if ($employees->isEmpty()) {
                    throw ValidationException::withMessages(['period' => 'Everyone chosen is already in a final pay run for '.$data['period'].'.']);
                }
            }

            return $this->storeRun($data, $kind, $leaver, $finalPayDate, $employees, $periodEnd, $catalog, $pulls, $pullRemarks, $excluded, $hrdfRate, $absentPosted, $overtimeWarnings, $absentRefused);
        });

        $msg = 'Draft payroll run created for '.$this->periodStart($data['period'])->format('F Y').'.';
        if ($missingDob > 0) {
            $msg .= ' Note: '.$missingDob.' employee(s) have no date of birth and were treated as below 60 (SOCSO Category 1) — set their DOB and recompute to confirm their contribution category.';
        }
        if ($overtimeWarnings !== []) {
            $msg .= ' Warning: overtime above the 104-hour monthly limit for '.implode(', ', $overtimeWarnings).'.';
        }
        if ($absentRefused !== []) {
            $msg .= ' Not cut, no longer a day without clock in: '.implode('; ', $absentRefused).'.';
        }

        return redirect()->route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly', 'step' => 'results', 'run' => $run->id])
            ->with('ok', $msg);
    }

    /**
     * Final Pay for several leavers in one press (SPEC-20261230 part B): one draft final pay run per
     * ticked person, each built exactly as createRun() builds a single one. Everyone is checked
     * first and every problem is named; nothing is created until there are none, and then all
     * runs are written in one transaction under the company lock, so a double click or a second
     * HR user at the same moment can never give anyone two final pays.
     */
    public function storeFinalRuns(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();

        $data = $request->validate([
            // The month chosen in the wizard: "Select all" picks its leavers; earlier months need confirm_earlier.
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'leavers' => ['required', 'array', 'min:1', 'max:200'],
            'leavers.*.employee_id' => ['required', 'integer', 'distinct'],
            'leavers.*.payment_date' => ['nullable', 'date'],
            'confirm_earlier' => ['nullable', 'boolean'],
            'pull_fixed' => ['nullable', 'boolean'],
            'pull_claims' => ['nullable', 'boolean'],
            'pull_overtime' => ['nullable', 'boolean'],
            'pull_unpaid' => ['nullable', 'boolean'],
            'pull_absent' => ['nullable', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'pull_remarks' => ['nullable', 'array'],
            'pull_remarks.*' => ['array'],
            'pull_remarks.*.*' => ['nullable', 'string', 'max:200'],
            'absent_days' => ['nullable', 'array'],
        ]);
        // The same pull rules as createRun(): a tick never sent counts as on, except absent days.
        $pulls = collect(PayrollRun::PULL_SOURCES)->mapWithKeys(fn (string $s) => [$s => $request->boolean('pull_'.$s, true)])->all();
        if ($request->boolean('pull_absent', false)) {
            $pulls['absent'] = true;
        }

        $ids = array_map(fn (array $l) => (int) $l['employee_id'], $data['leavers']);
        $payDates = array_combine($ids, array_map(fn (array $l) => $l['payment_date'] ?? null, $data['leavers']));
        // Tenant-scoped: another company's id is simply not found, and named by its number.
        $found = Employee::with('salaryStructure')->where('tenant_id', $tid)->whereIn('id', $ids)->get()->keyBy('id');

        /** @var array<int, list<array{0: string, 1: string}>> $problems per employee id, [English, Malay] */
        $problems = [];
        $general = [];
        $month = fn (string $period, bool $ms) => $this->periodStart($period)->locale($ms ? 'ms' : 'en')->translatedFormat('F Y');
        $tenant = app(CurrentTenant::class)->get();
        $readiness = app(PayrollReadiness::class);
        foreach ($readiness->employerGaps($tenant) as $gap) {
            $general[] = ['Company: '.$gap, 'Syarikat: '.$gap];
        }
        $pullRemarks = collect($data['pull_remarks'] ?? [])
            ->map(fn (array $byEmployee) => array_filter(array_map(fn ($text) => trim((string) $text), $byEmployee), fn (string $text) => $text !== ''))
            ->filter()->all();
        if (array_diff(array_keys($pullRemarks), PayrollRun::PULL_SOURCES) !== []
            || collect($pullRemarks)->flatMap(fn (array $byEmployee) => array_keys($byEmployee))->contains(fn ($id) => ! in_array((int) $id, $ids, true))) {
            $general[] = ['A note was sent for someone who is not ticked, or for something that is not pulled.', 'Catatan dihantar untuk orang yang tidak ditanda, atau untuk perkara yang tidak ditarik.'];
        }
        if (array_diff(array_map('intval', array_keys($data['absent_days'] ?? [])), $ids) !== []) {
            $general[] = ['Days without clock in were sent for someone who is not ticked.', 'Hari tanpa clock in dihantar untuk orang yang tidak ditanda.'];
        }

        /** @var list<array{leaver: Employee, period: string, lastDay: Carbon}> $ready */
        $ready = [];
        $absentPosted = [];
        foreach ($ids as $id) {
            $leaver = $found[$id] ?? null;
            if ($leaver === null) {
                $problems[$id][] = ['Employee #'.$id.' is not in this company.', 'Pekerja #'.$id.' bukan dalam syarikat ini.'];

                continue;
            }
            $name = $leaver->name;
            if ($leaver->salaryStructure === null) {
                $problems[$id][] = [$name.': no salary structure. Set up their pay first.', $name.': tiada struktur gaji. Tetapkan gaji mereka dahulu.'];

                continue;
            }
            if ($leaver->last_working_day === null) {
                $problems[$id][] = [$name.': no last working day recorded.', $name.': tiada tarikh kerja terakhir direkodkan.'];

                continue;
            }
            // Their run is always the month their last working day falls in, as with one leaver.
            $period = $leaver->last_working_day->format('Y-m');
            $lastDay = $this->lastWorkingDayFor($leaver, $period);
            if ($period < $data['period'] && ! $request->boolean('confirm_earlier')) {
                $problems[$id][] = [
                    $name.': last working day is in '.$month($period, false).', before '.$month($data['period'], false).'. Confirm they were not paid for that month already.',
                    $name.': hari kerja terakhir dalam '.$month($period, true).', sebelum '.$month($data['period'], true).'. Sahkan mereka belum dibayar bagi bulan itu.',
                ];
            }
            if (($conflict = $this->leaverConflict($tid, $leaver, $period)) !== null) {
                $problems[$id][] = [$conflict[0], $conflict[1]];
            }
            $gaps = $readiness->gapsFor($leaver)['blocking'];
            if ($gaps !== []) {
                $problems[$id][] = [$name.': missing '.implode(', ', $gaps).'.', $name.': tiada '.implode(', ', $gaps).'.'];
            }
            if ($pulls['absent'] ?? false) {
                [$undecided, $unpaid] = $this->absentDecisions(EloquentCollection::make([$leaver]), $period, $lastDay?->toDateString());
                if ($undecided > 0) {
                    $problems[$id][] = [
                        $name.': '.$undecided.' '.($undecided === 1 ? 'day' : 'days').' without clock in in '.$month($period, false).' still need Unpaid or Paid. Choose '.$month($period, false).' as the month to decide them, or untick days without clock in.',
                        $name.': '.$undecided.' hari tanpa clock in dalam '.$month($period, true).' masih perlu Tanpa gaji atau Bergaji. Pilih '.$month($period, true).' sebagai bulan untuk memutuskannya, atau nyahtanda hari tanpa clock in.',
                    ];
                }
                $absentPosted[$id] = $unpaid[$id] ?? [];
            }
            if (! isset($problems[$id])) {
                $ready[] = ['leaver' => $leaver, 'period' => $period, 'lastDay' => $lastDay];
            }
        }

        if ($problems !== [] || $general !== []) {
            $flat = [...collect($problems)->flatten(1)->all(), ...$general];

            return back()->withInput()
                ->withErrors(['leavers' => array_map(fn (array $pair) => $pair[0], $flat)])
                ->with('final_problems', ['people' => $problems, 'general' => $general]);
        }

        $catalog = PayrollItem::where('tenant_id', $tid)->get()->keyBy('code');
        $hrdfRate = HrdCorpLevy::rate((string) app(FeatureManager::class)->value($tenant, 'payroll.hrdf'));
        $overtimeWarnings = [];
        $absentRefused = [];
        usort($ready, fn (array $a, array $b) => strcmp((string) $a['leaver']->name, (string) $b['leaver']->name));

        $runs = DB::transaction(function () use ($tid, $ready, $data, $payDates, $catalog, $pulls, $pullRemarks, $hrdfRate, $absentPosted, &$overtimeWarnings, &$absentRefused) {
            // The same company lock createRun() takes: a second press waits here, then finds the
            // first press's drafts below and creates nothing.
            ClaimPayroll::lockForTenant();
            $runs = [];
            foreach ($ready as ['leaver' => $leaver, 'period' => $period, 'lastDay' => $lastDay]) {
                if (($conflict = $this->leaverConflict($tid, $leaver, $period)) !== null) {
                    throw ValidationException::withMessages(['leavers' => $conflict[0].' Nothing was created.']);
                }
                // Each person's preview notes stay with that person's run only.
                $notes = collect($pullRemarks)->map(fn (array $byEmployee) => array_intersect_key($byEmployee, [$leaver->id => true]))->filter()->all();
                $runs[] = $this->storeRun(
                    ['period' => $period, 'payment_date' => $payDates[$leaver->id] ?? null, 'remarks' => $data['remarks'] ?? null],
                    'final', $leaver, $lastDay?->toDateString(), EloquentCollection::make([$leaver]), $this->periodStart($period)->endOfMonth(),
                    $catalog, $pulls, $notes, [], $hrdfRate, isset($absentPosted[$leaver->id]) ? [$leaver->id => $absentPosted[$leaver->id]] : [], $overtimeWarnings, $absentRefused,
                );
            }
            if (count($runs) > 1) {
                AuditLog::record('Created final pay runs together', count($runs).' leavers · '.collect($ready)->map(fn (array $r) => $r['leaver']->name)->implode(', '));
            }

            return $runs;
        });

        $notes = '';
        if ($overtimeWarnings !== []) {
            $notes .= ' Warning: overtime above the 104-hour monthly limit for '.implode(', ', $overtimeWarnings).'.';
        }
        if ($absentRefused !== []) {
            $notes .= ' Not cut, no longer a day without clock in: '.implode('; ', $absentRefused).'.';
        }
        if (count($runs) === 1) {
            return redirect()->route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly', 'step' => 'results', 'run' => $runs[0]->id])
                ->with('ok', 'Draft payroll run created for '.$this->periodStart($runs[0]->period)->format('F Y').'.'.$notes);
        }

        return redirect()->route('app.screen', ['screen' => 'payroll-process', 'tab' => 'monthly', 'step' => 'results', 'runs' => collect($runs)->pluck('id')->implode(',')])
            ->with('ok', count($runs).' draft final pay runs created.'.$notes);
    }

    /**
     * How many listed days without clock in of these people's $period still wait for HR's Unpaid or
     * Paid, and every Unpaid decision a run then takes. buildMonthlyPayslips() cuts only the days
     * AbsentDays still allows and tells HR about the rest.
     *
     * @param  EloquentCollection<int, Employee>  $employees
     * @return array{0: int, 1: array<int, list<string>>}
     */
    private function absentDecisions(EloquentCollection $employees, string $period, ?string $cap): array
    {
        $listed = app(AbsentDays::class)->candidates($employees, $period, null, null, $cap);
        $decided = PayrollAbsentDecision::forMonth($employees->pluck('id')->all(), $period);
        $undecided = collect($listed)->sum(fn (array $c, int $id) => collect($c['days'])->reject(fn (array $d) => isset($decided[$id][$d['date']]))->count());

        return [$undecided, collect($decided)->map(fn (array $days) => array_keys(array_filter($days, fn (array $d) => $d['decision'] === 'unpaid')))->filter()->all()];
    }

    /**
     * Write one run and its payslips: createRun() and storeFinalRuns() both end here, inside the
     * company lock, after every check has passed.
     *
     * @param  array<string, mixed>  $data  validated period, payment_date, remarks and mid month fields
     * @param  EloquentCollection<int, Employee>  $employees
     * @param  Collection<string, PayrollItem>  $catalog
     * @param  array<string, bool>  $pulls
     * @param  array<string, array<int|string, string>>  $pullRemarks
     * @param  array<int, int>  $excluded
     * @param  array<int|string, array<int, string>>  $absentPosted
     * @param  array<int, string>  $overtimeWarnings
     * @param  array<int, string>  $absentRefused
     */
    private function storeRun(array $data, string $kind, ?Employee $leaver, ?string $finalPayDate, EloquentCollection $employees, Carbon $periodEnd, Collection $catalog, array $pulls, array $pullRemarks, array $excluded, float $hrdfRate, array $absentPosted, array &$overtimeWarnings, array &$absentRefused): PayrollRun
    {
        $run = new PayrollRun([
            'period' => $data['period'],
            'kind' => $kind,
            'employee_id' => $leaver?->id,
            'label' => $this->periodStart($data['period'])->format('F Y').['monthly' => '', 'mid_month' => ' mid month', 'bonus' => ' bonus', 'final' => ' final pay'][$kind],
            'run_by_id' => Auth::id(),
            'payment_date' => $data['payment_date'] ?? $finalPayDate,
            'pull_options' => $pulls,
            'pull_remarks' => $pullRemarks ?: null,
            'excluded_employee_ids' => $excluded ?: null,
            'remarks' => $data['remarks'] ?? null,
            'mid_month_basis' => $kind === 'mid_month' ? $data['mid_month_basis'] : null,
            'mid_month_value' => $kind === 'mid_month' ? ($data['mid_month_value'] ?? ($data['mid_month_basis'] === 'cutoff' ? 15 : 50)) : null,
        ]);
        // status is a lifecycle column excluded from $fillable — set it directly.
        $run->status = 'draft';
        $run->save();

        if ($kind === 'bonus') {
            $this->buildBonusPayslips($run, $employees, $periodEnd, $catalog);
        } elseif ($kind === 'mid_month') {
            $this->buildMidMonthPayslips($run, $employees, $catalog);
            // Everyone chosen joined after the cutoff (or left before the 1st). Throwing
            // rolls the empty run back and sends HR back to the form with their input.
            if (! $run->payslips()->exists()) {
                throw ValidationException::withMessages(['period' => 'Nobody is due a mid-month advance for '.$this->periodStart($run->period)->format('F Y').'. Everyone chosen joined after the cutoff day or had left before the month began.']);
            }
        } else {
            $this->buildMonthlyPayslips($run, $employees, $periodEnd, $catalog, $pulls, $hrdfRate, $overtimeWarnings, $absentPosted, $absentRefused);
            $absentCut = $run->payslips()->whereNotNull('absent_dates')->get(['absent_dates']);
            if ($absentCut->isNotEmpty()) {
                AuditLog::record('Confirmed days without clock in as unpaid', $run->label.' · '.$absentCut->sum(fn (Payslip $p) => count($p->absent_dates)).' days for '.$absentCut->count().' staff');
            }
        }

        $this->recalcTotals($run);
        $skipped = array_keys(array_filter($pulls, fn (bool $on) => ! $on));
        $note = $kind !== 'monthly' ? '' : ($skipped ? ' · not pulled: '.implode(', ', $skipped) : '').($excluded ? ' · excluded: '.count($excluded) : '');
        $remarkCount = collect($pullRemarks)->sum(fn (array $byEmployee) => count($byEmployee));
        $note .= $pullRemarks !== [] ? ' · pull notes: '.$remarkCount : '';
        AuditLog::record('Created payroll run', $run->label.' · '.$run->payslips()->count().' payslips'.$note);

        return $run;
    }

    /**
     * Who a $kind run for $period pays before the wizard's pick list: createRun() and the
     * pull preview both start here.
     *
     * @return EloquentCollection<int, Employee>
     */
    private function runEmployees(int $tid, string $kind, string $period, ?Employee $leaver): EloquentCollection
    {
        // A final run is that one leaver and nobody else — they may already be marked
        // resigned, so the "currently employed" allowlist below would miss them.
        return $leaver !== null ? EloquentCollection::make([$leaver]) : Employee::active()->with('salaryStructure')
            ->whereHas('salaryStructure')
            ->whereIn('status', ['active', 'probation', 'on_leave'])   // everyone currently employed (allowlist)
            // Anyone already paid out in a final run is done with payroll for good.
            ->whereNull('final_pay_run_id')
            // A draft final run has not stamped final_pay_run_id yet, but it already holds
            // this month's payslip for that leaver.
            ->when(in_array($kind, ['monthly', 'mid_month'], true), fn ($q) => $q->whereNotIn('id', $this->finalRunPayslips($period)->select('employee_id')))
            ->when($kind === 'bonus', fn ($q) => $q->whereIn('id', IndividualTransaction::where('tenant_id', $tid)
                ->forPeriod($period)->forBonusRun(true)->select('employee_id')))
            ->orderBy('name')->get();
    }

    /**
     * Approved, unpaid claims a run pulls for $employee, not already on any payslip.
     * $claimsDueBefore is the month's cut-off (ClaimPayroll), null for a final run; a
     * leaver whose last month this is takes everything.
     *
     * @param  array<int, string>  $leaverMonth  ClaimPayroll::leaverMonths()
     * @param  array<int, int>  $usedClaimIds
     * @return Collection<int, Claim>
     */
    private function pullableClaimsFor(Employee $employee, string $period, ?CarbonImmutable $claimsDueBefore, array $leaverMonth, array $usedClaimIds): Collection
    {
        $leavesByThisMonth = isset($leaverMonth[$employee->id]) && $leaverMonth[$employee->id] <= $period;
        $cutoffFor = $leavesByThisMonth ? null : $claimsDueBefore;

        return $employee->claims()
            ->where('status', 'approved')->whereNull('paid_at')
            ->whereNotIn('id', $usedClaimIds)
            ->when($cutoffFor, fn ($q) => $q->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<', $cutoffFor)))
            ->lockForUpdate()->get();
    }

    /** @return array<int, int> */
    private function usedClaimIds(): array
    {
        return Payslip::whereNotNull('claim_ids')->pluck('claim_ids')->flatten()->filter()->unique()->all();
    }

    /**
     * Process Payroll step 1, "Lihat": what each pull would take for the period, per person,
     * read through the same helpers buildMonthlyPayslips() uses. Reads only.
     */
    public function pullPreview(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $tid = app(CurrentTenant::class)->id();
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'kind' => ['required', Rule::in(['monthly', 'final'])],
            'employee_id' => ['nullable', 'integer'],
            // Final Pay for several leavers: each one is read for the month of their own last working day.
            'employee_ids' => ['nullable', 'array', 'max:200'],
            'employee_ids.*' => ['integer'],
        ]);
        $period = $data['period'];
        if ($data['kind'] === 'final') {
            $ids = array_map('intval', $data['employee_ids'] ?? array_filter([$data['employee_id'] ?? null]));
            $leavers = Employee::with('salaryStructure', 'department')->where('tenant_id', $tid)->whereNotNull('last_working_day')->whereHas('salaryStructure')
                ->whereIn('id', $ids)->orderBy('name')->get();
            $several = isset($data['employee_ids']);
            $sources = array_fill_keys(PayrollRun::PULL_SOURCES, []);
            foreach ($leavers as $leaver) {
                $own = $leaver->last_working_day->format('Y-m');
                // A single employee_id reads the posted month, as before; a list reads each leaver's own.
                foreach ($this->previewSources($tid, 'final', $several ? $own : $period, $leaver) as $source => $people) {
                    array_push($sources[$source], ...array_map(fn (array $p) => [...$p, 'period' => $own], $people));
                }
            }

            return response()->json(['sources' => $sources]);
        }

        return response()->json(['sources' => $this->previewSources($tid, $data['kind'], $period, null)]);
    }

    /**
     * What each pull would take for $period, per person: one leaver's final pay, or everyone the cycle pays.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function previewSources(int $tid, string $kind, string $period, ?Employee $leaver): array
    {
        $employees = $this->runEmployees($tid, $kind, $period, $leaver)->load('department');

        $usedClaimIds = $this->usedClaimIds();
        $usedOvertimeIds = $this->usedOvertimeIds(null);
        $usedLeaveIds = $this->usedUnpaidLeaveIds(null);
        $claimsDueBefore = $leaver !== null ? null : ClaimPayroll::firstMomentAfter($period);
        $leaverMonth = ClaimPayroll::leaverMonths($employees->pluck('id')->all());

        $sources = array_fill_keys(PayrollRun::PULL_SOURCES, []);
        foreach ($employees as $employee) {
            $person = ['id' => $employee->id, 'name' => $employee->name, 'staff_id' => $employee->staff_id, 'department' => $employee->department?->name];
            $rows = [
                'fixed' => $this->fixedTransactionLines($employee, $period)->map(fn (array $l) => [
                    'id' => $l['fixed_transaction_id'], 'date' => null, 'label' => $l['item']->name,
                    'qty' => (float) $l['amount'] * ($l['item']->type === 'deduction' ? -1 : 1), 'unit' => 'rm',
                ])->values()->all(),
                'overtime' => $this->pullableOvertimeFor($employee, $period, $usedOvertimeIds)->sortBy('ot_date')->map(fn (OvertimeRequest $o) => [
                    'id' => $o->id, 'date' => Carbon::parse($o->ot_date)->toDateString(), 'label' => '× '.round((float) $o->rate_multiplier, 2),
                    'qty' => (float) $o->hours, 'unit' => 'hours',
                ])->values()->all(),
                'claims' => $this->pullableClaimsFor($employee, $period, $claimsDueBefore, $leaverMonth, $usedClaimIds)->map(fn (Claim $c) => [
                    'id' => $c->id, 'date' => ($c->date ?? $c->created_at)?->toDateString(), 'label' => (string) ($c->title ?: $c->type),
                    'qty' => (float) $c->amount, 'unit' => 'rm',
                ])->values()->all(),
                'unpaid' => $this->pullableUnpaidLeaveFor($employee, $period, $usedLeaveIds)->sortBy('date_from')->map(fn (LeaveRequest $l) => [
                    'id' => $l->id, 'date' => $l->date_from->toDateString(), 'label' => $l->date_to->equalTo($l->date_from) ? '' : '→ '.$l->date_to->toDateString(),
                    'qty' => (float) $l->days, 'unit' => 'days',
                ])->values()->all(),
            ];
            $edit = [
                'fixed' => route('app.screen', ['screen' => 'payroll-transaction', 'tab' => 'fixed', 'emp' => $employee->id]),
                'overtime' => route('app.screen', ['screen' => 'overtime']),
                'claims' => route('app.screen', ['screen' => 'claims']),
                'unpaid' => route('app.screen', ['screen' => 'leave']),
            ];
            foreach ($rows as $source => $items) {
                if ($items !== []) {
                    $sources[$source][] = [...$person, 'items' => $items, 'edit_url' => $edit[$source]];
                }
            }
        }

        return $sources;
    }

    /**
     * Why a $kind run for $period cannot be created next to the runs already there, as
     * [field, message], or null. createRun() asks before and again inside the company lock.
     *
     * @return array{0: string, 1: string}|null
     */
    private function runConflict(int $tid, string $kind, string $period, ?Employee $leaver): ?array
    {
        if ($leaver !== null && ($conflict = $this->leaverConflict($tid, $leaver, $period)) !== null) {
            // The draft message has always followed the app locale; the other two are English.
            return ['employee_id', $conflict[2] && app()->isLocale('ms') ? $conflict[1] : $conflict[0]];
        }

        // Spec F10: still exactly one monthly run per tenant and period — but a bonus run
        // may sit alongside it in the same month, and there may be more than one of those
        // (two separate bonus payouts in December is an ordinary thing to do).
        $periodRuns = PayrollRun::where('tenant_id', $tid)->where('period', $period);
        if ($kind === 'monthly' && (clone $periodRuns)->where('kind', 'monthly')->exists()) {
            return ['period', 'A payroll run already exists for '.$period.'.'];
        }
        // Mid month is an advance the month-end run takes back, so it has to come first,
        // there is one per period, and month end waits until it is no longer a draft.
        if ($kind === 'mid_month' && (clone $periodRuns)->where('kind', 'monthly')->exists()) {
            return ['period', 'The '.$period.' month-end run already exists. A mid-month run has to come before it.'];
        }
        if ($kind === 'mid_month' && (clone $periodRuns)->where('kind', 'mid_month')->exists()) {
            return ['period', 'A mid-month run already exists for '.$period.'.'];
        }
        if ($kind === 'monthly' && (clone $periodRuns)->where('kind', 'mid_month')->where('status', 'draft')->exists()) {
            return ['period', 'The '.$period.' mid-month run is still a draft. Approve or delete the mid-month run first.'];
        }

        return null;
    }

    /**
     * Why $leaver cannot get a final pay run for $period, as [English, Malay, is a draft], or null.
     * Spec F10: one final pay run per person, never on top of their monthly payslip.
     *
     * @return array{0: string, 1: string, 2: bool}|null
     */
    private function leaverConflict(int $tid, Employee $leaver, string $period): ?array
    {
        // A draft final run has not stamped final_pay_run_id yet, so its payslip counts too.
        $finalRun = PayrollRun::where('tenant_id', $tid)->where('kind', 'final')
            ->whereHas('payslips', fn ($p) => $p->where('employee_id', $leaver->id))->first(['id', 'label', 'status']);
        if ($finalRun !== null && $finalRun->status === 'draft') {
            return [
                $leaver->name.' already has a draft final pay run ('.$finalRun->label.'). Review and finalise that draft, or delete it first to start again.',
                $leaver->name.' sudah ada draf gaji akhir ('.$finalRun->label.'). Semak dan muktamadkan draf itu, atau padamkannya dahulu jika mahu bermula semula.',
                true,
            ];
        }
        if ($finalRun !== null || Employee::whereKey($leaver->id)->whereNotNull('final_pay_run_id')->exists()) {
            return [$leaver->name.' has already been paid out in a final pay run.', $leaver->name.' sudah dibayar dalam run gaji akhir.', false];
        }
        // One payout per leaver per month: if the monthly run already carries their
        // (prorated) payslip, a final run on top would pay the same days twice.
        $inMonthly = Payslip::where('employee_id', $leaver->id)
            ->whereHas('payrollRun', fn ($r) => $r->where('period', $period)->where('kind', 'monthly'))->exists();
        if ($inMonthly) {
            return [
                $leaver->name.' already has a payslip in the '.$period.' monthly run. Delete that draft run and create it again after this final pay run, or pay them through the monthly run.',
                $leaver->name.' sudah ada slip gaji dalam run bulanan '.$period.'. Padamkan draf run itu dan cipta semula selepas run gaji akhir ini, atau bayar mereka melalui run bulanan.',
                false,
            ];
        }

        return null;
    }

    /**
     * Payslips in a final pay run for $period: a draft final run has not stamped
     * final_pay_run_id yet, but it already holds that leaver's month.
     *
     * @return Builder<Payslip>
     */
    private function finalRunPayslips(string $period): Builder
    {
        return Payslip::whereHas('payrollRun', fn ($r) => $r->where('period', $period)->where('kind', 'final'));
    }

    /**
     * One draft payslip per employee for an ordinary monthly run — everything the run
     * pulls (Fixed and Individual Transactions, claims, overtime, unpaid leave) plus the
     * statutory deductions. Moved out of createRun() unchanged when spec F10 split runs
     * by kind; buildBonusPayslips() is the other half.
     *
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<string, PayrollItem>  $catalog
     * @param  array<string, bool>  $pulls
     * @param  list<string>  $overtimeWarnings
     * @param  array<int|string, list<string>>  $absentPosted  ticked days without clock in, per employee id
     * @param  list<string>  $absentRefused  filled with the ticked days that are no longer cuttable
     */
    private function buildMonthlyPayslips(PayrollRun $run, Collection $employees, Carbon $periodEnd, Collection $catalog, array $pulls, float $hrdfRate, array &$overtimeWarnings, array $absentPosted = [], array &$absentRefused = []): void
    {
        $period = $run->period;
        // Decided again here, inside the company lock: only a day that is still a candidate is cut.
        $absentCandidates = $absentPosted === [] ? [] : app(AbsentDays::class)->candidates(
            $employees, $period, null, null, $run->isFinal() ? $this->lastWorkingDayFor($employees->first(), $period)?->toDateString() : null
        );
        // Claims already attached to any run must never be pulled again — prevents
        // double reimbursement across concurrent or sequential draft runs.
        $usedClaimIds = $this->usedClaimIds();
        // Same double-pull protection for approved overtime and unpaid leave.
        $usedOvertimeIds = $this->usedOvertimeIds(null);
        $usedLeaveIds = $this->usedUnpaidLeaveIds(null);

        // Claims cut-off (ClaimPayroll): only claims submitted by this month's cut-off day,
        // plus anything older still waiting. A leaver has no next run to roll into, so a
        // final pay run takes all their claims, and so does the monthly run of the month
        // they leave in (or any later one that still pays them).
        $claimsDueBefore = $run->isFinal() ? null : ClaimPayroll::firstMomentAfter($period);
        // The same last working day the claims status reads (ClaimPayroll::leaverMonths).
        $leaverMonth = ClaimPayroll::leaverMonths($employees->pluck('id')->all());

        foreach ($employees as $employee) {
            $structure = $employee->salaryStructure;
            $claims = $pulls['claims'] ? $this->pullableClaimsFor($employee, $period, $claimsDueBefore, $leaverMonth, $usedClaimIds) : collect();

            $overtimeRequests = $pulls['overtime'] ? $this->pullableOvertimeFor($employee, $period, $usedOvertimeIds) : collect();
            $pulledOvertimeGroups = $this->overtimeGroups($overtimeRequests);
            $pulledOvertimeHours = round($overtimeRequests->sum(fn (OvertimeRequest $o) => (float) $o->hours), 2);
            if ($pulledOvertimeHours > PayrollCalculator::OVERTIME_HOURS_CAP) {
                $overtimeWarnings[] = $employee->name.' ('.$pulledOvertimeHours.'h)';
            }
            $unpaidLeaveRequests = $pulls['unpaid'] ? $this->pullableUnpaidLeaveFor($employee, $period, $usedLeaveIds) : collect();
            $pulledUnpaidDays = round($unpaidLeaveRequests->sum(fn (LeaveRequest $l) => (float) $l->days), 2);
            [$absentDates, $refused] = AbsentDays::confirm($absentCandidates[$employee->id] ?? null, $absentPosted[$employee->id] ?? []);
            if ($refused !== []) {
                $absentRefused[] = $employee->name.': '.implode(', ', $refused);
            }
            $pulledUnpaidDays += count($absentDates);

            $age = $employee->date_of_birth === null ? null : (int) $employee->date_of_birth->diffInYears($periodEnd);
            // electedBefore1998 has no column — no tenant has data going back that far,
            // so every non-citizen falls under mandatory Part F.
            $epfPart = $this->epfPartFor($structure, $age);

            // Fixed Transactions replace salary_structures.allowances as the source of
            // recurring earnings/deductions (see migration 2026_08_25_200200) — split
            // by the transaction's own Payroll Item type.
            // Mid-month Fixed Transactions the mid-month run already paid are part of this
            // month's pay (statutory is worked out here on the whole month), so they come
            // in even with the pull unticked; the advance deduction then takes them back.
            $midMonthAdvance = $this->midMonthAdvanceFor($employee, $period);
            $ftLines = match (true) {
                $pulls['fixed'] => $this->fixedTransactionLines($employee, $period),
                $midMonthAdvance > 0 => $this->fixedTransactionLines($employee, $period, 'mid_month'),
                default => collect(),
            };
            $fixedEarnings = $ftLines->filter(fn (array $l) => $l['item']->type === 'earning');
            $fixedDeductions = $ftLines->filter(fn (array $l) => $l['item']->type === 'deduction');

            // Individual Transactions queued for this period — see
            // individualTransactionLinesForPeriod(), the same read path updatePayslip
            // uses, so a one-off queued before the run existed appears here exactly as
            // it would if it had been typed into the payslip edit form instead.
            $itLines = $this->individualTransactionLinesForPeriod($employee, $period);
            $individualEarnings = $itLines->filter(fn (array $l) => $l['item']->type === 'earning');
            $individualDeductions = $itLines->filter(fn (array $l) => $l['item']->type === 'deduction');

            // Spec F3: an incomplete month of service is paid by calendar days (s.18A),
            // but only for items flagged to prorate.
            $days = $this->employedDays($employee, $period);
            $basic = $this->generatedBasicFor($employee, $period, $catalog);

            $inputs = [
                // Basic salary is the employee record's (Employment tab / Progression), as in
                // Worksy. salary_structures.basic_salary is history only since 2026-09-29.
                'basic' => $basic,
                'allowances_total' => round($fixedEarnings->sum('amount'), 2),
                'fixed_deductions_total' => round($fixedDeductions->sum('amount'), 2),
                'fixed_earning_lines' => $fixedEarnings->map(fn (array $l) => [
                    'amount' => $l['amount'],
                    'epf_liable' => (bool) $l['item']->epf_liable,
                    'perkeso_liable' => (bool) $l['item']->perkeso_liable,
                    'hrdf_liable' => (bool) $l['item']->hrdf_liable,
                ])->values()->all(),
                'individual_earnings_total' => round($individualEarnings->sum('amount'), 2),
                'individual_deductions_total' => round($individualDeductions->sum('amount'), 2),
                'individual_earning_lines' => $individualEarnings->map(fn (array $l) => [
                    'amount' => $l['amount'],
                    'epf_liable' => (bool) $l['item']->epf_liable,
                    'perkeso_liable' => (bool) $l['item']->perkeso_liable,
                    'hrdf_liable' => (bool) $l['item']->hrdf_liable,
                ])->values()->all(),
                'claims_reimbursement' => $claims->sum('amount'),
                // Approved overtime/unpaid-leave populate the draft automatically — see
                // pullableOvertimeFor()/pullableUnpaidLeaveFor()/overtimeGroups(). One
                // group per distinct rate_multiplier found (3x public holiday, 1.5x
                // ordinary, ...) so the calculator multiplies each rate's raw hours
                // exactly once — never flattened into one ambiguous "equivalent hours"
                // figure that could be double-multiplied later.
                'overtime_groups' => $pulledOvertimeGroups,
                'unpaid_days' => $pulledUnpaidDays,
                'days_in_month' => $days['in_month'],
                'statutory_category' => $employee->statutoryCategory($periodEnd),
                'epf_part' => $epfPart,
                'epf_setup' => $structure->epfSetup(),
                'skbbk_opt_in' => (bool) $structure->skbbk_opt_in,
                'socso_exempt' => (bool) $structure->socso_exempt,
                // Spec F7: citizens only, and not when HR has marked the employee exempt.
                'hrdf_rate' => (($structure->nationality ?? 'citizen') === 'citizen' && ! $structure->hrdf_exempt) ? $hrdfRate : 0.0,
            ];
            $inputs = $this->withWageBaseFlags($inputs, $catalog);
            $comp = $this->calculator->compute($inputs);

            // PCB: the real LHDN computerised MTD calculation, year-to-date-aware —
            // see buildPcbInputs(). Two-pass like EPF/SOCSO above: compute gross/EPF
            // first, feed those into PCB, then recompute so the deduction flows into net.
            $exemptThisMonth = $this->exemptThisMonth($employee, $period, [
                ...$fixedEarnings->map(fn (array $l) => ['item' => $l['item'], 'amount' => (float) $l['amount']])->values()->all(),
                ...$individualEarnings->map(fn (array $l) => ['item' => $l['item'], 'amount' => (float) $l['amount']])->values()->all(),
            ]);
            $result = $this->pcb->calculate($this->buildPcbInputs($employee, $period, $comp, $structure, $epfPart, $exemptThisMonth));
            $inputs['pcb'] = $result->netNormalMtd;
            $inputs['pcb_additional'] = $result->additionalMtd;
            $inputs['zakat'] = (float) ($structure->zakat_monthly ?? 0);
            $inputs['cp38'] = PayrollCp38Month::amountFor($employee, $period);
            $inputs['mid_month_advance'] = $midMonthAdvance;
            $comp = $this->calculator->compute($inputs);

            // Computed amount columns are excluded from $fillable — forceFill them.
            // employee_id + claim_ids are fillable; payroll_run_id is set by the relation;
            // tenant_id is auto-filled by BelongsToTenant on save.
            $payslip = $run->payslips()->make([
                'employee_id' => $employee->id,
                'claim_ids' => $claims->pluck('id')->all() ?: null,
            ]);
            $payslip->forceFill($comp->toPayslipAttributes() + [
                'pcb_exempt_amount' => $exemptThisMonth,
                'days_employed' => $days['employed'],
                'days_in_month' => $days['in_month'],
                'overtime_request_ids' => $overtimeRequests->pluck('id')->all() ?: null,
                'pulled_overtime_hours' => $pulledOvertimeHours,
                'unpaid_leave_request_ids' => $unpaidLeaveRequests->pluck('id')->all() ?: null,
                'pulled_unpaid_days' => $pulledUnpaidDays,
                'absent_dates' => $absentDates ?: null,
            ])->save();
            $this->writePayslipLines($payslip, $comp, $ftLines, $itLines, $catalog);
        }
    }

    /**
     * Spec F10: a bonus run pays the Individual Transactions flagged for it and nothing
     * else — no basic salary, no Fixed Transactions, no claims, overtime or unpaid leave.
     *
     * EPF follows each item's own epf_liable flag (KWSP wages include bonus), while
     * SOCSO, EIS and the HRD Corp levy are forced to zero for the whole run: PERKESO's
     * published list of payments subject to contribution excludes the annual bonus, and
     * the levy's base is basic pay plus fixed allowances. That is a property of the run,
     * not of the item, so the item flags are deliberately overridden here.
     *
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<string, PayrollItem>  $catalog
     */
    private function buildBonusPayslips(PayrollRun $run, Collection $employees, Carbon $periodEnd, Collection $catalog): void
    {
        foreach ($employees as $employee) {
            $structure = $employee->salaryStructure;
            $itLines = $this->individualTransactionLinesForPeriod($employee, $run->period, true);
            $earnings = $itLines->filter(fn (array $l) => $l['item']->type === 'earning');
            $deductions = $itLines->filter(fn (array $l) => $l['item']->type === 'deduction');
            if ($itLines->isEmpty()) {
                continue;
            }

            $age = $employee->date_of_birth === null ? null : (int) $employee->date_of_birth->diffInYears($periodEnd);
            $epfPart = $this->epfPartFor($structure, $age);

            $inputs = [
                'basic' => 0.0,
                'individual_earnings_total' => round($earnings->sum('amount'), 2),
                'individual_deductions_total' => round($deductions->sum('amount'), 2),
                'individual_earning_lines' => $earnings->map(fn (array $l) => [
                    'amount' => $l['amount'],
                    'epf_liable' => (bool) $l['item']->epf_liable,
                    'perkeso_liable' => false,
                    'hrdf_liable' => false,
                ])->values()->all(),
                'statutory_category' => $employee->statutoryCategory($periodEnd),
                'epf_part' => $epfPart,
                'epf_setup' => $structure->epfSetup(),
                'skbbk_opt_in' => (bool) $structure->skbbk_opt_in,
                'hrdf_rate' => 0.0,
            ];
            $inputs = $this->withWageBaseFlags($inputs, $catalog);
            $comp = $this->calculator->compute($inputs);

            // PCB: the bonus is additional remuneration (spec D.b.2), taxed on top of the
            // month's normal pay — so the normal side of the calculation is the monthly
            // payslip for the same month when there is one, and a projection of it when
            // the bonus is paid before the monthly run exists. Only the additional half of
            // the result belongs to this payslip: the normal MTD is the monthly run's.
            [$normalGross, $normalEpf] = $this->normalRemunerationFor($employee, $run->period, $structure, $epfPart, $catalog);
            $result = $this->pcb->calculate($this->pcbInputsFor(
                $employee, $run->period, $structure,
                $normalGross, $normalEpf, $comp->gross, $comp->epfEmployee,
            ));
            $inputs['pcb'] = 0.0;
            $inputs['pcb_additional'] = $result->additionalMtd;
            $comp = $this->calculator->compute($inputs);

            $payslip = $run->payslips()->make(['employee_id' => $employee->id]);
            $payslip->forceFill($comp->toPayslipAttributes())->save();
            $payslip->lines()->createMany($this->individualLineAttrs($itLines, 0));
        }
    }

    /**
     * A mid-month run pays an advance on basic salary and nothing else: no allowances,
     * claims, overtime or unpaid leave, and no EPF, SOCSO, EIS, PCB, HRDF, zakat or CP38.
     * Statutory is worked out once, on the whole month, by the month-end run, which then
     * takes this advance back out of net pay (midMonthAdvanceFor()).
     *
     * Cutoff basis: salary × calendar days employed from the 1st to the cutoff day ÷ days
     * in the month. Percentage basis: salary × percent. Either way someone with no days
     * employed by the cutoff (day 15 for the percentage basis) gets no advance.
     *
     * Fixed and Individual Transactions HR set to the Mid Month cycle are paid here too,
     * still with no statutory. The month-end run counts them again in the full month's
     * gross and statutory, and its advance deduction (this payslip's net) evens it out.
     *
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<string, PayrollItem>  $catalog
     */
    private function buildMidMonthPayslips(PayrollRun $run, Collection $employees, Collection $catalog): void
    {
        $byCutoff = $run->mid_month_basis === 'cutoff';
        $cutoffDate = $this->periodStart($run->period)->day($byCutoff ? (int) $run->mid_month_value : 15);

        foreach ($employees as $employee) {
            $lastDay = $this->lastWorkingDayFor($employee, $run->period);
            $days = Proration::days($run->period, $employee->joined_at, $lastDay !== null && $lastDay->lt($cutoffDate) ? $lastDay : $cutoffDate);
            if ($days['employed'] === 0) {
                continue;
            }
            $salary = (float) ($employee->salary ?? 0);
            $advance = $byCutoff
                ? Proration::prorate($salary, $days['employed'], $days['in_month'])
                : round($salary * (int) $run->mid_month_value / 100, 2);

            $ftLines = $this->fixedTransactionLines($employee, $run->period, 'mid_month');
            $itLines = $this->individualTransactionLinesForPeriod($employee, $run->period, false, 'mid_month');
            $sum = fn (Collection $lines, string $type) => round($lines->filter(fn (array $l) => $l['item']->type === $type)->sum('amount'), 2);

            // Empty wage-base lines put every statutory base at zero, so no EPF, SOCSO,
            // EIS or HRDF; PCB is never passed in.
            $comp = $this->calculator->compute([
                'basic' => $advance,
                'allowances_total' => $sum($ftLines, 'earning'),
                'fixed_deductions_total' => $sum($ftLines, 'deduction'),
                'individual_earnings_total' => $sum($itLines, 'earning'),
                'individual_deductions_total' => $sum($itLines, 'deduction'),
                'lines' => [],
                'overtime_flags' => [],
            ]);

            $payslip = $run->payslips()->make(['employee_id' => $employee->id]);
            $payslip->forceFill($comp->toPayslipAttributes() + [
                'days_employed' => $days['employed'],
                'days_in_month' => $days['in_month'],
            ])->save();
            $this->writePayslipLines($payslip, $comp, $ftLines, $itLines, $catalog);
        }
    }

    /** Net pay already handed to this employee in the period's mid-month run, which the month-end or final payslip takes back. */
    private function midMonthAdvanceFor(Employee $employee, string $period): float
    {
        return round((float) Payslip::where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($q) => $q->where('period', $period)->where('kind', 'mid_month'))
            ->sum('net_pay'), 2);
    }

    /**
     * The normal remuneration (Y1) and its EPF (K1) that a bonus run's PCB has to sit on
     * top of: the same month's monthly payslip when one exists — draft or finalized, the
     * figures are the same money either way — otherwise a projection from the employee's
     * current salary and Fixed Transactions, exactly as createRun() would have computed
     * them. Nothing is saved.
     *
     * @param  Collection<string, PayrollItem>  $catalog
     * @return array{0: float, 1: float}
     */
    private function normalRemunerationFor(Employee $employee, string $period, ?SalaryStructure $structure, ?string $epfPart, Collection $catalog): array
    {
        $monthly = Payslip::where('employee_id', $employee->id)
            ->whereHas('payrollRun', fn ($q) => $q->where('period', $period)->where('kind', 'monthly'))
            ->first();

        if ($monthly !== null) {
            // Same split buildPcbInputs() makes: overtime and any bonus already on the
            // monthly payslip are not part of the EPF wage this K1 is taken on, and pay
            // covered by a yearly exemption cap is out of the taxable base (spec F8).
            $epfWage = max(0.0, round((float) $monthly->gross - (float) $monthly->bonus - (float) $monthly->overtime_amount, 2));

            return [
                round(max(0.0, (float) $monthly->gross - (float) $monthly->bonus - (float) $monthly->pcb_exempt_amount), 2),
                $this->epf->contribution($epfWage, $epfPart, $structure !== null ? $structure->epfSetup() : [])['employee'],
            ];
        }

        $ftLines = $this->fixedTransactionLines($employee, $period);
        $fixedEarnings = $ftLines->filter(fn (array $l) => $l['item']->type === 'earning');
        $projected = $this->calculator->compute($this->withWageBaseFlags([
            'basic' => (float) ($employee->salary ?? 0),
            'allowances_total' => round($fixedEarnings->sum('amount'), 2),
            'fixed_earning_lines' => $fixedEarnings->map(fn (array $l) => [
                'amount' => $l['amount'],
                'epf_liable' => (bool) $l['item']->epf_liable,
                'perkeso_liable' => (bool) $l['item']->perkeso_liable,
                'hrdf_liable' => (bool) $l['item']->hrdf_liable,
            ])->values()->all(),
            'epf_part' => $epfPart,
            'epf_setup' => $structure !== null ? $structure->epfSetup() : [],
            'skbbk_opt_in' => (bool) (($structure !== null ? $structure->skbbk_opt_in : null) ?? false),
        ], $catalog));

        return [$projected->gross, $projected->epfEmployee];
    }

    public function updatePayslip(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        // recheckAbsentDays() recalculates a locked payslip too: dropping a day that is no longer absent only lowers the cut.
        if ($request->attributes->get('absent_recheck')) {
            abort_unless($payslip->payrollRun->isEditable(), 422, 'This payroll run is finalized and locked.');
        } else {
            $this->assertPayslipEditable($payslip);
        }
        // Spec F10: a bonus payslip is nothing but the individual transactions flagged for
        // the bonus run — recomputing it through the monthly path would put SOCSO/EIS and
        // the levy back on it and tax the bonus as normal pay. Change the transaction and
        // regenerate the run instead.
        abort_if($payslip->payrollRun->isBonus(), 422, 'A bonus payslip is edited through its individual transaction — change that and create the bonus run again.');
        // A mid-month payslip is basic salary only, worked out from the run's basis.
        abort_if($payslip->payrollRun->isMidMonth(), 422, 'A mid-month payslip cannot be edited. Delete the mid-month run and create it again.');

        $data = $request->validate([
            // Blank/absent = use the auto-pulled figure (approved overtime for this
            // period); a value here overrides it verbatim, exactly like pcb_override.
            // Always RAW hours — the same unit the pulled per-rate lines show — paired
            // with overtime_multiplier below so there is only ever one unit on screen.
            'overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:744'],
            // Not enforced against the Employment Act minimums (1.5x normal day, 2x rest
            // day, 3x public holiday) — the day type lives in attendance, not here, and a
            // company may choose to pay above the minimum. Defaults to 1.5x when omitted.
            'overtime_multiplier' => ['nullable', 'numeric', 'min:1', 'max:10'],
            'bonus' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            // Blank/absent = use the auto-pulled figure (approved unpaid leave for this
            // period); a value here overrides it verbatim.
            'unpaid_days' => ['nullable', 'numeric', 'min:0', 'max:31'],
            // Null/blank = go with the computed PCB; a value here overrides it verbatim
            // and survives future recomputes until cleared (see PayrollCalculator).
            'pcb_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            // Statutory, unpaid-leave and claims overrides from the payslip review. Same
            // rule as pcb_override, except absent = keep the stored override (it sticks);
            // only a submitted blank clears it.
            'epf_employee_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'epf_employer_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'socso_employee_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'socso_employer_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'eis_employee_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'eis_employer_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'unpaid_deduction_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'claims_reimbursement_override' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            // Not overrides: these two save to the staff's own standing setting, so next
            // month carries them. Blank/absent = leave the setting alone; 0 removes zakat.
            'zakat_monthly' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'skbbk_opt_in' => ['nullable', 'boolean'],
            // Blank/absent = keep the generated (possibly prorated) basic; a value here
            // is HR's own figure and sticks until the run is regenerated.
            'basic' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            // Individual Transactions: a one-off earning/deduction against a Payroll Item,
            // an amount, and an optional remark — replaces the old free-form add_name/
            // ded_name pairs so every payslip amount traces back to a catalogue item.
            // tx_id/tx_known_ids make the sync id-aware (see syncIndividualTransactions):
            // tx_id is this row's individual_transactions id if it already existed when
            // the form was rendered (blank = a new row); tx_known_ids is every id the
            // form was rendered with, so a row created elsewhere after the page loaded is
            // never touched by this save. Ownership of every id is re-checked server-side
            // (scoped to this employee/period/tenant) rather than trusted from the request.
            'tx_id' => ['array'], 'tx_id.*' => ['nullable', 'integer'],
            'tx_known_ids' => ['array'], 'tx_known_ids.*' => ['nullable', 'integer'],
            'tx_item_id' => ['array'], 'tx_item_id.*' => [
                'nullable',
                Rule::exists('payroll_items', 'id')->where('tenant_id', $payslip->tenant_id)->where('active', true)
                    ->whereNotIn('code', self::FT_FORBIDDEN_ITEM_CODES),
            ],
            'tx_amount' => ['array'], 'tx_amount.*' => ['nullable', 'numeric', 'min:0.01', 'max:10000000'],
            'tx_remark' => ['array'], 'tx_remark.*' => ['nullable', 'string', 'max:255'],
        ]);

        // Basic, allowances/Fixed Transactions and claims reimbursement stay as generated;
        // only variable inputs are editable here. Recompute the full payslip from those.
        $periodEnd = $this->periodStart($payslip->payrollRun->period)->endOfMonth();
        $age = $payslip->employee->date_of_birth === null ? null : (int) $payslip->employee->date_of_birth->diffInYears($periodEnd);
        $structure = $payslip->employee->salaryStructure;
        // electedBefore1998 has no column — see the same note in createRun(). $structure
        // is genuinely nullable (not every employee has a salary structure row) —
        // Larastan false-positives "nullsafe.neverNull" on ?-> here, so this is written
        // as an explicit null check to sidestep that rather than silence it.
        $epfPart = $this->epfPartFor($structure, $age);

        // overtime_hours/unpaid_days: null or '' (never submitted, or explicitly cleared)
        // means "use the pulled figure"; any other value — including 0 — is HR's override
        // and wins, exactly like pcb_override just above. Locked inside a transaction
        // (lockForUpdate, same as createRun) so two concurrent recomputes across different
        // draft runs can't both pull the same OvertimeRequest/LeaveRequest.
        $rawOvertimeHours = $request->input('overtime_hours');
        $overtimeOverridden = $rawOvertimeHours !== null && $rawOvertimeHours !== '';
        $rawOvertimeMultiplier = $request->input('overtime_multiplier');
        $rawUnpaidDays = $request->input('unpaid_days');
        $unpaidOverridden = $rawUnpaidDays !== null && $rawUnpaidDays !== '';
        // Reset to Default sets this attribute: basic goes back to what a fresh run would give.
        $resetBasic = (bool) $request->attributes->get('reset_basic', false);
        $rawBasic = $request->input('basic');
        $basicOverridden = ! $resetBasic && $rawBasic !== null && $rawBasic !== '';

        $overrideInputs = [];
        foreach (PayslipComputation::OVERRIDE_KEYS as $key) {
            $overrideInputs[$key] = $request->has($key) ? ($data[$key] ?? null) : $payslip->{$key};
        }

        $absentDropped = [];
        $comp = DB::transaction(function () use (
            $request, $data, $payslip, $overrideInputs, $structure, $epfPart, $periodEnd,
            $overtimeOverridden, $rawOvertimeHours, $rawOvertimeMultiplier, $unpaidOverridden, $rawUnpaidDays,
            $basicOverridden, $rawBasic, $resetBasic, &$absentDropped,
        ) {
            if ($structure !== null) {
                $structure->fill(array_filter([
                    'zakat_monthly' => $data['zakat_monthly'] ?? null,
                    'skbbk_opt_in' => isset($data['skbbk_opt_in']) ? (bool) $data['skbbk_opt_in'] : null,
                ], fn ($v) => $v !== null));
                if ($structure->isDirty()) {
                    $structure->save();
                    AuditLog::record('Updated salary structure', $payslip->employee->name.' · zakat / SKBBK from payslip review');
                }
            }

            // recheckAbsentDays() changes only the absent days: the overtime and unpaid leave this payslip already holds stay as they are.
            $recheck = (bool) $request->attributes->get('absent_recheck');
            $overtimeRequests = match (true) {
                $recheck => OvertimeRequest::whereIn('id', $payslip->overtime_request_ids ?? [])->get(),
                ! $payslip->payrollRun->pulls('overtime') => collect(),
                default => $this->pullableOvertimeFor($payslip->employee, $payslip->payrollRun->period, $this->usedOvertimeIds($payslip->id)),
            };
            $pulledOvertimeGroups = $this->overtimeGroups($overtimeRequests);
            $pulledOvertimeHours = round($overtimeRequests->sum(fn (OvertimeRequest $o) => (float) $o->hours), 2);
            // Confirmed days without clock in stay, unless one stopped being a candidate (e.g. leave approved since).
            $absentDates = $payslip->absent_dates ?? [];
            // HR's current Unpaid / Paid decisions, both ways: a day since marked Paid drops, one since marked Unpaid is cut.
            $absentWanted = AbsentDays::decidedDates($payslip->employee_id, $payslip->payrollRun, $absentDates, AbsentDays::mayAddCut($payslip, $payslip->payrollRun));
            if ($absentDates !== [] || $absentWanted !== []) {
                $period = $payslip->payrollRun->period;
                $candidate = app(AbsentDays::class)->candidates(collect([$payslip->employee]), $period, $payslip->payroll_run_id, null,
                    $payslip->payrollRun->isFinal() ? $this->lastWorkingDayFor($payslip->employee, $period)?->toDateString() : null)[$payslip->employee_id] ?? null;
                $held = $absentDates;
                [$absentDates, $absentDropped] = AbsentDays::confirm($candidate, $absentWanted);
                $absentDropped = collect($held)->diff($absentDates)->sort()->values()->all();
            }
            $pullableUnpaid = fn () => $this->pullableUnpaidLeaveFor($payslip->employee, $payslip->payrollRun->period, $this->usedUnpaidLeaveIds($payslip->id));
            $unpaidLeaveRequests = match (true) {
                ! $payslip->payrollRun->pulls('unpaid') => $recheck ? LeaveRequest::whereIn('id', $payslip->unpaid_leave_request_ids ?? [])->get() : collect(),
                // A dropped day that is now approved unpaid leave moves to that leave, as a normal save would pull it;
                // unrelated leave approved since stays out of a recheck.
                $recheck => LeaveRequest::whereIn('id', $payslip->unpaid_leave_request_ids ?? [])->get()->merge($pullableUnpaid()->filter(
                    fn (LeaveRequest $l) => collect($absentDropped)->contains(fn (string $d) => $d >= $l->date_from->toDateString() && $d <= $l->date_to->toDateString())
                ))->unique('id')->values(),
                default => $pullableUnpaid(),
            };
            $pulledUnpaidDays = round($unpaidLeaveRequests->sum(fn (LeaveRequest $l) => (float) $l->days), 2) + count($absentDates);

            $baseInputs = [
                'basic' => $basicOverridden ? (float) $rawBasic : $payslip->basic,
                'allowances_total' => $payslip->allowances_total,
                'fixed_deductions_total' => $payslip->fixed_deductions_total,
                // While an override is stored the column holds HR's figure, so the real
                // computed amount comes back from the linked claims (needed when it is cleared).
                'claims_reimbursement' => $payslip->claims_reimbursement_override !== null
                    ? (float) Claim::whereIn('id', $payslip->claim_ids ?? [])->sum('amount')
                    : $payslip->claims_reimbursement,
                'bonus' => $data['bonus'] ?? 0,
                'statutory_category' => $payslip->employee->statutoryCategory($periodEnd),
                'epf_part' => $epfPart,
                'epf_setup' => $structure?->epfSetup() ?? [],
                'skbbk_opt_in' => (bool) $structure?->skbbk_opt_in,
                'socso_exempt' => (bool) $structure?->socso_exempt,
                // A payslip HR already carried forward keeps that policy across recomputes.
                'carry_forward' => $payslip->carried_forward_amount > 0,
                // Spec F7: citizens only, and not when HR has marked the employee exempt.
                'hrdf_rate' => (($structure->nationality ?? 'citizen') === 'citizen' && ! $structure->hrdf_exempt)
                    ? HrdCorpLevy::rate((string) app(FeatureManager::class)->value(app(CurrentTenant::class)->get(), 'payroll.hrdf'))
                    : 0.0,
            ];

            if ($overtimeOverridden) {
                // HR's own figure: raw hours at HR's chosen multiplier (defaults to the
                // standard 1.5x ordinary rate) — the exact same unit the pulled per-rate
                // lines show, so there is no second "equivalent hours" conversion left
                // to get wrong.
                $baseInputs['overtime_groups'] = [[
                    'hours' => (float) $rawOvertimeHours,
                    'multiplier' => ($rawOvertimeMultiplier !== null && $rawOvertimeMultiplier !== '')
                        ? (float) $rawOvertimeMultiplier : PayrollCalculator::OVERTIME_MULTIPLIER,
                ]];
            } else {
                // Pulled: one group per distinct rate_multiplier found among the approved
                // requests for this period — see overtimeGroups(). Each group's raw hours
                // get multiplied by its own rate exactly once.
                $baseInputs['overtime_groups'] = $pulledOvertimeGroups;
            }
            $baseInputs['unpaid_days'] = $unpaidOverridden ? (float) $rawUnpaidDays : $pulledUnpaidDays;
            $baseInputs['days_in_month'] = $payslip->days_in_month;
            $baseInputs += $overrideInputs;

            $catalog = PayrollItem::where('tenant_id', $payslip->tenant_id)->get()->keyBy('code');
            if ($resetBasic) {
                $baseInputs['basic'] = $this->generatedBasicFor($payslip->employee, $payslip->payrollRun->period, $catalog);
            }

            // Individual Transactions: adding/editing/removing a one-off here writes into
            // the same individual_transactions table the standalone Individual
            // Transactions screen uses (syncIndividualTransactions) — never a parallel
            // mechanism — then reads back from that same table
            // (individualTransactionLinesForPeriod), the identical path createRun() uses.
            // tx_known_ids must actually be present on the request — its absence means
            // this isn't a genuine render of the edit form (a partial/hand-made request),
            // so the sync is skipped entirely rather than reading a missing array as "the
            // form knew about nothing" and deleting every row for this employee/period.
            if ($request->has('tx_known_ids')) {
                $this->syncIndividualTransactions(
                    $payslip->employee, $payslip->payrollRun->period,
                    $request->input('tx_id', []), $request->input('tx_item_id', []),
                    $request->input('tx_amount', []), $request->input('tx_remark', []),
                    $request->input('tx_known_ids', []),
                    $payslip->payrollRun->isBonus(),
                );
            }
            $individualLines = $this->individualTransactionLinesForPeriod($payslip->employee, $payslip->payrollRun->period, $payslip->payrollRun->isBonus());
            $individualEarnings = $individualLines->filter(fn (array $l) => $l['item']->type === 'earning');
            $individualDeductions = $individualLines->filter(fn (array $l) => $l['item']->type === 'deduction');
            $baseInputs['individual_earnings_total'] = round($individualEarnings->sum('amount'), 2);
            $baseInputs['individual_deductions_total'] = round($individualDeductions->sum('amount'), 2);
            $baseInputs['individual_earning_lines'] = $individualEarnings->map(fn (array $l) => [
                'amount' => $l['amount'],
                'epf_liable' => (bool) $l['item']->epf_liable,
                'perkeso_liable' => (bool) $l['item']->perkeso_liable,
                'hrdf_liable' => (bool) $l['item']->hrdf_liable,
            ])->values()->all();

            // Re-derive each Fixed Transaction earning's own wage-base flags from the lines
            // frozen at run generation, so editing bonus/overtime here doesn't silently
            // re-base a non-EPF-liable Fixed Transaction (e.g. travel allowance) as EPF-liable.
            // A payslip with no fixed-transaction-sourced lines (pre-Fixed-Transaction, or an
            // employee with none) falls through to withWageBaseFlags' single lumped
            // Fixed Allowance fallback against allowances_total.
            $fixedEarningLines = $payslip->lines()->where('source', 'fixed-transaction')->where('type', 'earning')->get();
            if ($fixedEarningLines->isNotEmpty()) {
                // A legacy line, or one whose catalogue item has since been deleted, has no
                // payrollItem — Larastan false-positives "nullsafe.neverNull" on the ?->
                // below even though the relation is genuinely nullable, so this is written
                // as an explicit null check to sidestep that rather than silence it.
                $baseInputs['fixed_earning_lines'] = $fixedEarningLines->map(fn (PayslipLine $l) => [
                    'amount' => (float) $l->amount,
                    'epf_liable' => (bool) (($l->payrollItem !== null ? $l->payrollItem->epf_liable : null) ?? true),
                    'perkeso_liable' => (bool) (($l->payrollItem !== null ? $l->payrollItem->perkeso_liable : null) ?? true),
                    'hrdf_liable' => (bool) (($l->payrollItem !== null ? $l->payrollItem->hrdf_liable : null) ?? false),
                ])->all();
            }

            $baseInputs = $this->withWageBaseFlags($baseInputs, $catalog);

            // First pass: gross + EPF, needed to split normal vs. additional remuneration
            // for PCB. Second pass: feed the computed PCB back in so it flows into net.
            $comp = $this->calculator->compute($baseInputs);
            $exemptThisMonth = $this->exemptThisMonth($payslip->employee, $payslip->payrollRun->period, [
                ...$fixedEarningLines->map(fn (PayslipLine $l) => ['item' => $l->payrollItem, 'amount' => (float) $l->amount])->values()->all(),
                ...$individualEarnings->map(fn (array $l) => ['item' => $l['item'], 'amount' => (float) $l['amount']])->values()->all(),
            ]);
            $result = $this->pcb->calculate($this->buildPcbInputs($payslip->employee, $payslip->payrollRun->period, $comp, $structure, $epfPart, $exemptThisMonth));
            $comp = $this->calculator->compute($baseInputs + [
                'pcb' => $result->netNormalMtd,
                'pcb_additional' => $result->additionalMtd,
                'zakat' => (float) ($structure->zakat_monthly ?? 0),
                'cp38' => PayrollCp38Month::amountFor($payslip->employee, $payslip->payrollRun->period),
                'mid_month_advance' => $this->midMonthAdvanceFor($payslip->employee, $payslip->payrollRun->period),
                // Same rule as the other overrides: absent keeps HR's figure, blank clears it.
                'pcb_override' => $request->has('pcb_override') ? ($data['pcb_override'] ?? null) : $payslip->pcb_override,
            ]);

            // toPayslipAttributes() deliberately omits claim_ids, so the reimbursement
            // linkage set at run creation survives edits. Amount columns are excluded from
            // $fillable — forceFill them. overtime_request_ids/unpaid_leave_request_ids are
            // refreshed every recompute (not frozen like claim_ids) — reserving whatever is
            // currently eligible and releasing anything no longer eligible (e.g. an OT
            // request that got rejected after the last save) back to the pool, whether or
            // not HR's own override is what actually drives the amount used above.
            $payslip->forceFill($comp->toPayslipAttributes() + [
                'pcb_exempt_amount' => $exemptThisMonth,
                'overtime_request_ids' => $overtimeRequests->pluck('id')->all() ?: null,
                'pulled_overtime_hours' => $pulledOvertimeHours,
                'overtime_overridden' => $overtimeOverridden,
                'unpaid_leave_request_ids' => $unpaidLeaveRequests->pluck('id')->all() ?: null,
                'pulled_unpaid_days' => $pulledUnpaidDays,
                'absent_dates' => $absentDates ?: null,
                'unpaid_days_overridden' => $unpaidOverridden,
                'basic_overridden' => ! $resetBasic && ($basicOverridden || $payslip->basic_overridden),
            ])->save();
            $this->refreshVariableLines($payslip, $comp, $individualLines, $catalog);
            // A basic override must reach the itemised salary line too, or the payslip
            // prints the old basic and papers over the gap with an adjustment row.
            $payslip->lines()->where('source', 'salary')->update(['amount' => round($comp->basic, 2)]);
            // Keep the itemised claim line in step with a claims override (or its clearing).
            $claimLine = $payslip->lines()->where('source', 'claim')->first();
            if ($claimLine !== null) {
                $claimLine->update(['amount' => round($comp->claimsReimbursement, 2)]);
            } elseif ($comp->claimsReimbursement > 0) {
                $payslip->lines()->create($this->lineAttrs($catalog, 'claim-reimbursement', 'Claim Reimbursement', 'earning', $comp->claimsReimbursement, null, 'claim', (int) ($payslip->lines()->max('sort_order') ?? -1) + 1));
            }
            $this->syncCarriedForward($payslip, $comp);

            return $comp;
        });

        $this->recalcTotals($payslip->payrollRun);
        AuditLog::record('Updated payslip', $payslip->employee->name.' · '.$payslip->payrollRun->label.($absentDropped ? ' · days without clock in no longer cut: '.implode(', ', $absentDropped) : ''));

        return redirect()->route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $payslip->payroll_run_id, 'payslip' => $payslip->id])
            ->with('ok', 'Payslip updated for '.$payslip->employee->name.' (net RM '.number_format($comp->netPay, 2).').'
                .($absentDropped ? ' No longer cut, leave or a clock in was recorded since: '.implode(', ', $absentDropped).'.' : ''));
    }

    /** A payslip is editable while its run is not finalized and HR has not locked it. */
    private function assertPayslipEditable(Payslip $payslip): void
    {
        abort_unless($payslip->payrollRun->isEditable(), 422, 'This payroll run is finalized and locked.');
        abort_if($payslip->locked_at !== null, 423, 'This payslip is locked. Unlock it first.');
    }

    /** Lock a draft payslip: every writer refuses it until it is unlocked. */
    public function lockPayslip(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        abort_unless($payslip->payrollRun->isEditable(), 422, 'This payroll run is finalized and locked.');

        $payslip->forceFill(['locked_at' => now(), 'locked_by_id' => Auth::id()])->save();
        AuditLog::record('Locked payslip', $payslip->employee->name.' · '.$payslip->payrollRun->label);

        return back()->with('ok', 'Payslip locked for '.$payslip->employee->name.'.');
    }

    public function unlockPayslip(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        abort_unless($payslip->payrollRun->isEditable(), 422, 'This payroll run is finalized and locked.');

        $payslip->forceFill(['locked_at' => null, 'locked_by_id' => null])->save();
        AuditLog::record('Unlocked payslip', $payslip->employee->name.' · '.$payslip->payrollRun->label);

        return back()->with('ok', 'Payslip unlocked for '.$payslip->employee->name.'.');
    }

    /**
     * Reset to Default: drop every manual override (PCB, statutory, unpaid leave, claims,
     * basic, overtime hours, unpaid days) and recalculate. Bonus and Individual Transactions
     * are real one-offs, not overrides, so they stay.
     */
    public function resetPayslip(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        $this->assertPayslipEditable($payslip);

        $blank = array_fill_keys([...PayslipComputation::OVERRIDE_KEYS, 'pcb_override', 'overtime_hours', 'overtime_multiplier', 'unpaid_days', 'basic'], '');
        $request->merge($blank + ['bonus' => $payslip->bonus]);
        $request->attributes->set('reset_basic', true);
        $response = $this->updatePayslip($request, $payslip);
        AuditLog::record('Reset payslip to default', $payslip->employee->name.' · '.$payslip->payrollRun->label);

        return $response;
    }

    /**
     * "Kira semula slip ini": recalculate only the payslips of this run whose confirmed days
     * without clock in are no longer absent days, through updatePayslip() with every override
     * HR typed kept, so those dates drop. Works on a locked payslip and on an approved run;
     * as with any edit of an approved run, the approval stays.
     */
    public function recheckAbsentDays(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($run);
        abort_unless($run->isEditable(), 422, 'This payroll run is finalized and locked.');

        // No pay figures in the audit line: line managers can read Audit Logs.
        $done = $byHand = $addedBy = $removedBy = [];
        foreach (app(AbsentDays::class)->staleForRun($run, $this->absentCapFor($run)) as $item) {
            $payslip = $run->payslips()->with(['payrollRun', 'employee'])->findOrFail($item['payslip_id']);
            // Only these four values reach updatePayslip: the query string is cleared too, so nothing else posted
            // (basic, tx_*, overrides) can change a locked or approved payslip. Absent keys keep their stored value.
            $request->query->replace([]);
            $request->replace([
                'bonus' => $payslip->bonus,
                'overtime_hours' => $payslip->overtime_overridden ? $payslip->overtime_hours : '',
                'overtime_multiplier' => $payslip->overtime_overridden ? $payslip->overtime_multiplier : '',
                'unpaid_days' => $payslip->unpaid_days_overridden ? $payslip->unpaid_days : '',
            ]);
            $request->attributes->set('absent_recheck', true);
            $before = $payslip->absent_dates ?? [];
            $this->updatePayslip($request, $payslip);
            $after = $payslip->fresh()->absent_dates ?? [];
            $done[] = $item['name'].': '.implode(', ', array_keys($item['dates']));
            // What the recalculation did: a day since marked Unpaid is added, a day no longer absent or marked Paid is removed.
            if ($added = array_values(array_diff($after, $before))) {
                $addedBy[] = $item['name'].': '.implode(', ', $added);
            }
            if ($removed = array_values(array_diff($before, $after))) {
                $removedBy[] = $item['name'].': '.implode(', ', $removed);
            }
            foreach ($item['unpaid_by_hand'] as [$hintEn, $hintMs]) {
                $byHand[] = $item['name'].': '.$hintEn.' / '.$hintMs;
            }
        }
        if ($done !== []) {
            AuditLog::record('Recalculated payslips for days no longer without clock in', $run->label.' · '.implode('; ', $done));
        }

        return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])
            ->with('ok', $done === [] ? 'Nothing to recalculate. / Tiada apa untuk dikira semula.' : 'Recalculated. / Dikira semula.'
                .($addedBy === [] ? '' : ' Days now cut: '.implode('; ', $addedBy).'. / Hari kini dipotong: '.implode('; ', $addedBy).'.')
                .($removedBy === [] ? '' : ' Days no longer cut: '.implode('; ', $removedBy).'. / Hari tidak lagi dipotong: '.implode('; ', $removedBy).'.')
                .($byHand === [] ? ' Finalize when ready. / Muktamadkan apabila sedia.' : ' '.implode(' ', $byHand)));
    }

    /** A final run's last working day (also from the offboarding case), the same cap createRun and updatePayslip use. */
    private function absentCapFor(PayrollRun $run): ?string
    {
        $leaver = $run->isFinal() ? $run->payslips()->with('employee')->first()?->employee : null;

        return $leaver === null ? null : $this->lastWorkingDayFor($leaver, $run->period)?->toDateString();
    }

    /** The payslip remark, printed in the PDF REMARK box. */
    public function updatePayslipRemark(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        $this->assertPayslipEditable($payslip);

        $data = $request->validate(['notes' => ['nullable', 'string', 'max:255']]);
        $payslip->forceFill(['notes' => $data['notes'] ?? null])->save();
        AuditLog::record('Updated payslip remark', $payslip->employee->name.' · '.$payslip->payrollRun->label);

        return back()->with('ok', 'Remark saved for '.$payslip->employee->name.'.');
    }

    /** Spec F5: the one field that changes after finalize, set only here. */
    public function markPaid(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($run);
        abort_unless($run->status === 'finalized', 422, 'Only a finalized run can be marked paid.');
        abort_if($run->paid_at !== null, 422, 'Already marked paid.');

        DB::transaction(function () use ($run) {
            // Checked again on the locked row: an unlock at the same moment must not end as a draft marked paid.
            $locked = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'finalized' && $locked->paid_at === null, 422, 'This run changed in the meantime. Reload the page.');
            $locked->forceFill(['paid_at' => now()])->save();
        });
        AuditLog::record('Marked payroll paid', $run->label);

        return back()->with('ok', $run->label.' marked paid.');
    }

    /** Spec F4: HR confirms the employee's written consent for deductions above the s.24 cap. */
    public function confirmDeductionConsent(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        $this->assertPayslipEditable($payslip);

        $payslip->forceFill(['deduction_consent_confirmed' => ! $payslip->deduction_consent_confirmed])->save();
        AuditLog::record($payslip->deduction_consent_confirmed ? 'Confirmed deduction consent' : 'Withdrew deduction consent', $payslip->employee->name.' · '.$payslip->payrollRun->label);

        return back()->with('ok', 'Consent '.($payslip->deduction_consent_confirmed ? 'recorded' : 'withdrawn').' for '.$payslip->employee->name.'.');
    }

    /**
     * Spec F4 "deduct next month": cap this month's deductions at gross, net becomes zero,
     * the shortfall is queued as next period's Individual Transaction (subject to the same
     * 50% cap there when that run is created).
     */
    /**
     * Spec F10: let a held final pay go. HR does this once LHDN clears the CP22A (or the
     * 90-day wait is over), which is a judgement call outside the system — so the reason
     * is required and audited, and the payslip keeps who released it and when.
     */
    public function releaseHold(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        abort_if($payslip->locked_at !== null, 423, 'This payslip is locked. Unlock it first.');
        abort_unless((bool) $payslip->held_for_cp22a, 422, 'This payslip is not being held.');

        $data = $request->validate(['reason' => ['required', 'string', 'max:240']]);

        $payslip->forceFill([
            'held_for_cp22a' => false,
            'hold_released_at' => now(),
            'hold_released_by_id' => Auth::id(),
        ])->save();

        AuditLog::record('Released final pay hold', $payslip->employee?->name.' · '.$payslip->payrollRun->label.' · '.$data['reason']);

        return back()->with('ok', 'Final pay released. It is in the bank file from now on.');
    }

    public function carryForward(Request $request, Payslip $payslip): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($payslip);
        $this->assertPayslipEditable($payslip);
        abort_if($payslip->payrollRun->isFinal(), 422, 'A final pay run has no next month to carry into. Lower the deductions on this payslip until net pay is zero or more, and recover the rest from the employee directly.');
        abort_unless($payslip->net_pay < 0, 422, 'Net pay is not negative.');

        DB::transaction(function () use ($payslip) {
            $shortfall = round(-$payslip->net_pay, 2);
            $payslip->forceFill([
                'total_deductions' => round($payslip->total_deductions - $shortfall, 2),
                'net_pay' => 0.0,
                'carried_forward_amount' => $shortfall,
            ])->save();
            $this->syncCarriedForward($payslip, null);
            $this->recalcTotals($payslip->payrollRun);
            AuditLog::record('Carried shortfall to next month', $payslip->employee->name.' · '.$payslip->payrollRun->label.' · RM '.number_format($shortfall, 2));
        });

        return back()->with('ok', 'Shortfall carried to next month for '.$payslip->employee->name.'.');
    }

    /**
     * Keep next period's carried-forward Individual Transaction equal to the payslip's
     * carried_forward_amount: create, update or remove it. Tagged by remark so a recompute
     * finds its own row and never touches a one-off HR typed.
     */
    private function syncCarriedForward(Payslip $payslip, ?PayslipComputation $comp): void
    {
        $amount = $comp !== null ? $comp->carriedForward : (float) $payslip->carried_forward_amount;
        if ($comp !== null) {
            $payslip->forceFill(['carried_forward_amount' => $amount])->save();
        }
        $nextPeriod = $this->periodStart($payslip->payrollRun->period)->addMonth()->format('Y-m');
        $remark = 'Carried forward from '.$payslip->payrollRun->label;
        $existing = IndividualTransaction::where('employee_id', $payslip->employee_id)->forPeriod($nextPeriod)->where('remarks', $remark)->first();

        if ($amount <= 0) {
            $existing?->delete();

            return;
        }
        $item = PayrollItem::where('tenant_id', $payslip->tenant_id)->where('code', 'other-deduction')->firstOrFail();
        if ($existing) {
            $existing->update(['amount' => $amount]);
        } else {
            IndividualTransaction::create(['employee_id' => $payslip->employee_id, 'payroll_item_id' => $item->id, 'period' => $nextPeriod, 'amount' => $amount, 'remarks' => $remark, 'created_by_id' => Auth::id()]);
        }
    }

    public function approveRun(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($run);
        abort_unless($run->status === 'draft', 422);

        DB::transaction(function () use ($run) {
            // Checked again on the locked row: a finalize at the same moment must not be turned back into approved.
            $locked = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'draft', 422, 'This run changed in the meantime. Reload the page.');
            // status is excluded from $fillable (lifecycle column) — set it directly.
            $locked->forceFill(['status' => 'approved', 'approved_by_id' => Auth::id()])->save();
        });
        AuditLog::record('Approved payroll run', $run->label);

        return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])->with('ok', $run->label.' payroll approved. Finalize to issue payslips.');
    }

    public function finalizeRun(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($run);

        // Four-eyes control: when enabled, a run must be approved before it can be
        // finalized. Off (default) keeps the single-operator draft→finalized shortcut.
        if (app(FeatureManager::class)->enabled(app(CurrentTenant::class)->get(), 'payroll.four_eyes')) {
            $finalizable = ['approved'];
            abort_unless($run->status === 'approved', 422, 'This run must be approved before it can be finalized.');
        } else {
            $finalizable = ['draft', 'approved'];
            abort_unless(in_array($run->status, $finalizable, true), 422);
        }

        // Spec F5: a pay date is required at finalize and must be within seven days of the
        // period end (EA s.19) unless HR gives a reason, which is audited.
        $data = $request->validate([
            'payment_date' => [$run->payment_date ? 'nullable' : 'required', 'date'],
            'pay_date_override_reason' => ['nullable', 'string', 'max:240'],
        ], ['payment_date.required' => 'Set the pay date before finalizing (EA s.19: wages are due within seven days of the period end).']);
        // Validation guarantees one of the two is present.
        $payDate = CarbonImmutable::parse($data['payment_date'] ?? $run->payment_date);
        $late = $payDate->gt($run->payByDate());
        $overrideReason = $data['pay_date_override_reason'] ?? null;
        if ($late && blank($overrideReason)) {
            return back()->withErrors(['payment_date' => 'Pay date '.$payDate->format('j M Y').' is later than the seventh day after the period end ('.$run->payByDate()->format('j M Y').'). EA s.19 requires payment within seven days; give a reason to override.'])->withInput();
        }

        // Spec F4 guards: a payslip over the s.24 deduction cap needs recorded consent, and
        // a negative net is not payable until HR carries the shortfall forward.
        $slips = $run->payslips()->with('employee')->get();
        $unconsented = $slips->filter(fn (Payslip $p) => $p->deduction_cap_exceeded && ! $p->deduction_consent_confirmed);
        if ($unconsented->isNotEmpty()) {
            $names = $unconsented->map(fn (Payslip $p) => $p->employee->name)->implode(', ');

            return $this->finalizeBlocked($run, $unconsented, app()->isLocale('ms')
                ? 'Belum difinalize. Potongan melebihi 50% gaji (Akta Kerja s.24) tanpa kebenaran bertulis direkod untuk: '.$names.'. Buka slip gaji setiap seorang di Semakan Gaji dan tekan "Pekerja beri kebenaran bertulis" selepas anda terima kebenaran bertulis mereka, atau kurangkan potongan.'
                : 'Not finalized. Deductions are over 50% of wages (Employment Act s.24) with no written consent recorded for: '.$names.'. Open each payslip in Payroll Review and press "Employee consented in writing" once you hold their written consent, or lower the deductions.');
        }
        $negative = $slips->filter(fn (Payslip $p) => $p->net_pay < 0);
        if ($negative->isNotEmpty()) {
            $names = $negative->map(fn (Payslip $p) => $p->employee->name)->implode(', ');
            $ms = app()->isLocale('ms');

            // A final pay run has no next month, so Carry to next month is refused there (carryForward).
            return $this->finalizeBlocked($run, $negative, match (true) {
                $run->isFinal() && $ms => 'Belum difinalize. Gaji bersih di bawah sifar untuk: '.$names.'. Run gaji akhir tiada bulan depan, jadi kurangkan potongan pada slip gaji itu di Semakan Gaji sehingga gaji bersih sifar atau lebih, dan tuntut bakinya terus daripada pekerja.',
                $run->isFinal() => 'Not finalized. Net pay is below zero for: '.$names.'. A final pay run has no next month, so lower the deductions on that payslip in Payroll Review until net pay is zero or more, and recover the rest from the employee directly.',
                $ms => 'Belum difinalize. Gaji bersih di bawah sifar untuk: '.$names.'. Buka slip gaji setiap seorang di Semakan Gaji dan tekan "Bawa ke bulan depan" supaya kekurangan itu dipotong daripada gaji bulan depan.',
                default => 'Not finalized. Net pay is below zero for: '.$names.'. Open each payslip in Payroll Review and press "Carry to next month" so the shortfall is taken from next month\'s pay.',
            });
        }

        DB::transaction(function () use ($run, $finalizable, $payDate, $late, $overrideReason) {
            // Checked again on the locked row: a second finalize or a delete at the same moment sees the committed status.
            $locked = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, $finalizable, true), 422, 'This run changed in the meantime. Reload the page.');
            // A confirmed day without clock in that has since gained leave or a clock in must not be cut.
            // Refuse and change nothing: HR recalculates those payslips first (recheckAbsentDays).
            if (($stale = app(AbsentDays::class)->staleForRun($locked, $this->absentCapFor($locked))) !== []) {
                throw new HttpResponseException(redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])
                    ->with('absentStale', [$run->id => $stale])
                    ->withErrors(['absent_stale' => 'Not finalized: '.collect($stale)->map(fn (array $s) => $s['name'].': '.collect($s['dates'])->pluck(0)->implode(', '))->implode('; ').'. Recalculate these payslips first.']));
            }
            // status + finalized_at are excluded from $fillable — set them directly.
            $locked->forceFill([
                'status' => 'finalized',
                'finalized_at' => now(),
                'approved_by_id' => $locked->approved_by_id ?? Auth::id(),
                'payment_date' => $payDate->toDateString(),
                'pay_date_override_reason' => $late ? $overrideReason : null,
            ])->save();
            if ($late) {
                AuditLog::record('Pay date later than seven days', $run->label.' · '.$payDate->format('j M Y').' · '.$overrideReason);
            }

            $payslips = $run->payslips()->with('employee')->get();

            // A payslip whose claims HR set to 0 paid none of them: they leave it, stay
            // approved and are free for a later payslip or for cancelling.
            foreach ($payslips as $payslip) {
                if ($payslip->claim_ids && $payslip->claims_reimbursement_override !== null && (float) $payslip->claims_reimbursement_override === 0.0) {
                    AuditLog::record('Claims left unpaid at finalize (claims set to 0)', $payslip->employee?->name.' · '.$run->label.' · claim ids '.implode(', ', $payslip->claim_ids));
                    $payslip->forceFill(['claim_ids' => null])->save();
                }
            }

            // Mark every approved claim that was reimbursed in this run as paid.
            $claimIds = $payslips->flatMap(fn ($p) => $p->claim_ids ?? [])->unique()->values();
            if ($claimIds->isNotEmpty()) {
                Claim::whereIn('id', $claimIds)->where('status', 'approved')
                    ->update(['status' => 'paid', 'paid_at' => now()]);
            }

            // Same for the overtime and unpaid-leave requests this run pulled in — paid_at
            // both closes the loop on the source request and (via pullableOvertimeFor's/
            // pullableUnpaidLeaveFor's whereNull('paid_at')) keeps it out of every future
            // run's pool for good. Marked whether or not HR overrode the figure used —
            // the requests were still consumed by this payslip either way.
            $overtimeIds = $payslips->flatMap(fn ($p) => $p->overtime_request_ids ?? [])->unique()->values();
            if ($overtimeIds->isNotEmpty()) {
                OvertimeRequest::whereIn('id', $overtimeIds)->update(['paid_at' => now()]);
            }
            $unpaidLeaveIds = $payslips->flatMap(fn ($p) => $p->unpaid_leave_request_ids ?? [])->unique()->values();
            if ($unpaidLeaveIds->isNotEmpty()) {
                LeaveRequest::whereIn('id', $unpaidLeaveIds)->update(['paid_at' => now()]);
            }

            // Spec F10/F11: a leaver is paid out for good here — no later monthly run
            // picks them up — and the money itself waits while the CP22A is unsettled.
            if ($run->isFinal()) {
                foreach ($payslips as $payslip) {
                    $employee = $payslip->employee;
                    if ($employee === null) {
                        continue;
                    }
                    $payslip->forceFill(['held_for_cp22a' => $this->notices->holdsFinalPay($employee)])->save();
                    $employee->forceFill(['final_pay_run_id' => $run->id])->save();
                    if ($payslip->held_for_cp22a) {
                        AuditLog::record('Held final pay for CP22A', $employee->name.' · '.$run->label.' · released by hand once LHDN clears the CP22A');
                    }
                }
            }

            // Spec F12: open this month's agency filings so the Deadlines tab and the
            // reminder digest have something to track from the moment the run is closed.
            // A mid-month advance carries no statutory, so it owes no filing of its own.
            $tenant = app(CurrentTenant::class)->get();
            if ($tenant !== null && ! $run->isMidMonth()) {
                $this->calendar->openFor($run, $tenant);
            }

            AuditLog::record('Finalized payroll run', $run->label.' · '.$payslips->count().' payslips issued');
        });

        // Spec F13: staff see nothing until the run is published. HR may do both at once.
        if ($request->boolean('publish_now')) {
            if (! $this->publish($run)) {
                return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])->with('ok', $run->label.' payroll finalized. It was already published, so nobody was notified again.');
            }

            return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])->with('ok', $run->label.' payroll finalized, payslips published and employees notified in the app and by email.');
        }

        return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])->with('ok', $run->label.' payroll finalized. Publish it when staff should see their payslips.');
    }

    /**
     * Finalize refused over named payslips: back to the payout screen with the reason and a
     * link to each payslip in Payroll Review, where the fix (consent, carry forward) is made.
     *
     * @param  EloquentCollection<int, Payslip>  $slips
     */
    private function finalizeBlocked(PayrollRun $run, EloquentCollection $slips, string $message): RedirectResponse
    {
        return back()->withErrors(['finalize' => $message])->withInput()->with('finalizeSlips', [
            $run->id => $slips->map(fn (Payslip $p) => [
                'name' => $p->employee->name,
                'url' => route('app.screen', ['screen' => 'payroll-review', 'tab' => 'individual', 'run' => $run->id, 'payslip' => $p->id]),
            ])->values()->all(),
        ]);
    }

    /**
     * Spec F13: release the payslips of a finalized run to staff. Separate from finalize
     * so HR can close the figures, check the bank file and only then let everyone see
     * their slip. Once only — a second publish would re-notify everybody. Unlock clears
     * published_at, so publishing the corrected run emails staff again.
     */
    public function publishRun(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->assertTenant($run);
        abort_unless($run->status === 'finalized', 422, 'Only a finalized run can be published.');
        abort_if($run->isPublished(), 422, 'This run has already been published.');
        // Checked again under a row lock inside publish(): two requests at once publish once.
        abort_unless($this->publish($run), 422, 'This run has already been published.');

        return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])->with('ok', $run->label.' payslips published and employees notified in the app and by email.');
    }

    /**
     * Stamps published_at, sends the in-app notice and queues the PayslipPublished email
     * to every employee with a login, each about their own slip only (an employee with no
     * user account gets neither and HR hands over the PDF). An archived leaver keeps the
     * in-app notice but gets no email, since they can no longer open payroll-my or the PDF
     * and the link would be dead. The emails go out only after the transaction commits, and
     * a mail failure is reported but never undoes the publish. totals.emailed_on_publish
     * tells payroll:payslip-ready on the 5th not to send them again; a republish after
     * unlock emails again, as the slip has changed.
     *
     * The run row is locked and published_at read again inside the transaction, so of two
     * requests at the same moment exactly one publishes, notifies and emails. Returns false,
     * having changed and sent nothing, when another request already published the run or
     * it is no longer finalized (unlocked in the meantime).
     */
    private function publish(PayrollRun $run): bool
    {
        $payslips = collect();

        $published = DB::transaction(function () use ($run, &$payslips) {
            $locked = PayrollRun::whereKey($run->id)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== 'finalized' || $locked->published_at !== null) {
                return false;
            }
            $payslips = $run->payslips()->with('employee.user')->get();

            // totals is the computed cache column; the mark rides along until the run is next recalculated in draft.
            $run->forceFill(['published_at' => now(), 'totals' => [...($locked->totals ?? []), 'emailed_on_publish' => true]])->save();

            foreach ($payslips as $payslip) {
                $userId = $payslip->employee?->user_id;
                if ($userId === null) {
                    continue;
                }
                AppNotification::send(
                    $userId,
                    'Payslip ready',
                    'Your '.$run->label.' payslip is available · net RM '.number_format($payslip->net_pay, 2),
                    route('app.screen', 'payroll-my'),
                );
            }

            AuditLog::record('Published payroll run', $run->label.' · '.$payslips->count().' payslips released to staff, in-app notice to those with a login, email to those who can still open it');

            return true;
        });

        if (! $published) {
            return false;
        }

        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;
            $user = $employee?->user;
            if ($user === null || $employee->isArchived()) {
                continue;
            }
            try {
                $user->notify(new PayslipPublished($payslip));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return true;
    }

    /**
     * Delete a payroll run and every payslip/line it generated. A draft run is cheap to
     * remove — nothing outside it has been touched yet — so any HR/management operator
     * may delete it after a plain confirm(). A finalized run already consumed real
     * records (claims marked paid, overtime/unpaid-leave requests marked paid_at), so
     * deleting it must undo every one of those consumptions or they are lost for good —
     * see the reversal block below, which mirrors finalizeRun()'s consumption line for
     * line. Open to HR (it is their job, not the director's) as well as the management
     * tier, and gated behind typing the exact period back, on top of the browser confirm() every destructive action here already
     * gets — see payroll.blade.php.
     */
    public function destroyRun(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->assertTenant($run);
        $wasFinalized = $run->status === 'finalized';

        if ($wasFinalized) {
            $this->authorizePay($request);
            $data = $request->validate(['confirm_period' => ['required', 'string']]);
            abort_unless($data['confirm_period'] === $run->period, 422, 'Type the period exactly ('.$run->period.') to confirm deleting a finalized run.');
        } else {
            $this->authorizeAdmin($request);
        }

        abort_if($run->payslips()->whereNotNull('locked_at')->exists(), 423, 'A payslip in this run is locked. Unlock it before deleting the run.');
        // Spec F12: once a filing has gone to an agency the run behind it is history.
        $filed = PayrollSubmission::where('payroll_run_id', $run->id)->whereNotNull('submitted_at')->exists();
        abort_if($filed, 422, 'This run has already been filed with an agency; it cannot be deleted.');
        // The month-end run has already taken this advance back out of net pay.
        abort_if($run->isMidMonth() && PayrollRun::where('tenant_id', $run->tenant_id)->where('period', $run->period)->where('kind', 'monthly')->exists(),
            422, 'The '.$run->period.' month-end run already deducts this mid-month advance. Delete the month-end run first.');

        $label = $run->label;
        $period = $run->period;

        DB::transaction(function () use ($run, $wasFinalized) {
            // Checked again on the locked row: a draft finalized at the same moment would be deleted without releasing what it consumed.
            $locked = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            abort_unless(($locked->status === 'finalized') === $wasFinalized, 422, 'This run changed in the meantime. Reload the page.');
            $payslips = $run->payslips()->get();

            if ($wasFinalized) {
                $this->releaseConsumedRecords($payslips);
            } elseif (! PayrollRun::where('tenant_id', $run->tenant_id)->where('period', $nextPeriod = $this->periodStart($run->period)->addMonth()->format('Y-m'))->exists()) {
                // The shortfall this draft carried forward goes with it (same remark tag syncCarriedForward() uses), or a redo deducts it again.
                // Left alone once next month has a run: that run's payslip already holds it.
                IndividualTransaction::whereIn('employee_id', $payslips->where('carried_forward_amount', '>', 0)->pluck('employee_id'))
                    ->forPeriod($nextPeriod)->where('remarks', 'Carried forward from '.$run->label)->delete();
            }

            foreach ($payslips as $payslip) {
                $payslip->lines()->delete();
            }
            PayrollSubmission::where('payroll_run_id', $run->id)->delete();
            $run->payslips()->delete();
            $run->delete();
        });

        // Loud on purpose for a finalized run — this is the one action in payroll that
        // unwinds records other parts of the app already treated as settled.
        AuditLog::record(
            $wasFinalized ? 'DELETED FINALIZED PAYROLL RUN' : 'Deleted draft payroll run',
            $label.' ('.$period.')'.($wasFinalized ? ' · claims/overtime/unpaid-leave reversed to unpaid' : ''),
        );

        return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($period, 0, 4)])->with('ok', $label.' payroll run deleted.');
    }

    /**
     * Put a finalized run back to draft so HR can correct its payslips and finalize it
     * again, instead of deleting the whole run (Worksy's Payroll Control "unlock").
     * Finalize is the re-lock. The payslips stay, but everything finalize consumed is
     * released: the draft editor re-pulls overtime and unpaid leave on every save and
     * only sees requests with no paid_at, so leaving them marked paid would silently
     * drop those lines from the first edit.
     *
     * Refused once the money or the filing has gone out (marked paid, or a submission
     * sent), and while any later month is finalized — that month's PCB was worked out
     * from this one's year-to-date, so it would quietly go stale.
     */
    public function unlockRun(Request $request, PayrollRun $run): RedirectResponse
    {
        $this->assertTenant($run);
        $this->authorizePay($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:240']]);

        abort_unless($run->status === 'finalized', 422, 'Only a finalized run can be unlocked.');
        abort_if($run->paid_at !== null, 422, 'This run is marked paid. Put the correction in next month\'s payroll instead.');
        $filed = PayrollSubmission::where('payroll_run_id', $run->id)->whereNotNull('submitted_at')->exists();
        abort_if($filed, 422, 'This run has already been filed with an agency; it cannot be unlocked.');
        abort_if($run->isMidMonth() && PayrollRun::where('tenant_id', $run->tenant_id)->where('period', $run->period)->where('kind', 'monthly')->exists(),
            422, 'The '.$run->period.' month-end run already deducts this mid-month advance. Unlock or delete the month-end run first.');
        $later = PayrollRun::where('tenant_id', $run->tenant_id)->where('period', '>', $run->period)
            ->where('status', 'finalized')->orderBy('period')->first();
        abort_if($later !== null, 422, $later?->label.' is already finalized and its PCB used this month\'s figures. Unlock '.$later?->label.' first.');

        DB::transaction(function () use ($run) {
            // Checked again and written on the locked row: a publish or mark-paid at the same moment
            // is seen here, and published_at is cleared even though the bound model read it as null.
            $locked = PayrollRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'finalized' && $locked->paid_at === null, 422, 'This run changed in the meantime. Reload the page.');
            $payslips = $run->payslips()->get();
            $this->releaseConsumedRecords($payslips);

            // A final-pay run stamps the leaver as paid out for good; finalize stamps it again.
            if ($run->isFinal()) {
                Employee::where('final_pay_run_id', $run->id)->update(['final_pay_run_id' => null]);
            }

            // status/finalized_at are lifecycle columns outside $fillable. Unpublished so
            // staff don't see figures that are about to change; publish again after.
            $locked->forceFill(['status' => 'draft', 'finalized_at' => null, 'approved_by_id' => null, 'published_at' => null])->save();
        });

        AuditLog::record('UNLOCKED FINALIZED PAYROLL RUN', $run->label.' ('.$run->period.') · '.$data['reason']);

        return redirect()->route('app.screen', ['screen' => 'payroll-payment', 'tab' => 'payout', 'year' => substr($run->period, 0, 4), 'run' => $run->id])
            ->with('ok', $run->label.' unlocked. Edit the payslips, then finalize and publish it again.');
    }

    /**
     * Undo what finalizeRun() consumed for these payslips — claims back to approved,
     * overtime and unpaid-leave requests back to unpaid — so a draft run (or a future
     * run, after a delete) can pull them again. Mirrors finalizeRun()'s three
     * consumption blocks exactly, in reverse.
     *
     * @param  Collection<int, Payslip>  $payslips
     */
    private function releaseConsumedRecords(Collection $payslips): void
    {
        $claimIds = $payslips->flatMap(fn ($p) => $p->claim_ids ?? [])->unique()->values();
        if ($claimIds->isNotEmpty()) {
            Claim::whereIn('id', $claimIds)->where('status', 'paid')
                ->update(['status' => 'approved', 'paid_at' => null]);
        }
        $overtimeIds = $payslips->flatMap(fn ($p) => $p->overtime_request_ids ?? [])->unique()->values();
        if ($overtimeIds->isNotEmpty()) {
            OvertimeRequest::whereIn('id', $overtimeIds)->update(['paid_at' => null]);
        }
        $unpaidLeaveIds = $payslips->flatMap(fn ($p) => $p->unpaid_leave_request_ids ?? [])->unique()->values();
        if ($unpaidLeaveIds->isNotEmpty()) {
            LeaveRequest::whereIn('id', $unpaidLeaveIds)->update(['paid_at' => null]);
        }
    }

    // ── Helpers ───────────────────────────────────────────────────

    private function authorizeAdmin(Request $request): void
    {
        $this->authorizePay($request);
    }

    /**
     * Assemble one month's PcbInputs for an employee from their statutory profile
     * (marital status from the Employee record — the single source since the reconcile
     * migration 2026_08_25_200300; everything else payroll-specific from SalaryStructure),
     * the year-to-date figures (PcbYearToDate), and this month's computed gross/EPF
     * ($comp, from a first PayrollCalculator pass with no PCB yet).
     *
     * $comp->bonus is treated as the spec's "additional remuneration" (Yt); everything
     * else in gross is "normal remuneration" (Y1). The EPF attributable to the bonus
     * (Kt) is the difference between EPF on the full month's pay and EPF on the pay
     * excluding the bonus — EpfCalculator gives both.
     */
    /**
     * EPF Part for this person, or null when no EPF is due: HR set the EPF scheme to Exempt
     * (an intern, say), or they are 75 or over. electedBefore1998 has no column, so every
     * non-citizen falls under mandatory Part F.
     */
    private function epfPartFor(?SalaryStructure $structure, ?int $age): ?string
    {
        if ($structure !== null && $structure->epf_scheme === 'exempt') {
            return null;
        }

        return $this->epf->part(($structure !== null ? $structure->nationality : null) ?? 'citizen', $age, false);
    }

    private function buildPcbInputs(Employee $employee, string $period, PayslipComputation $comp, ?SalaryStructure $structure, ?string $epfPart, float $exemptThisMonth = 0.0): PcbInputs
    {
        // Category derivation lives on PcbCalculator (also reused by Cp8dData for the
        // C.P.8D text file's "Category of employee" field) — never re-derive it here.
        $category = PcbCalculator::categoryFor($employee, $structure);

        // $epfPart is the same Part letter the caller's first PayrollCalculator pass
        // used for $comp — passed in rather than re-derived so it can't drift from the
        // employee's real age/nationality (re-deriving with a null age would silently
        // assume under-60 Part A and misstate a 60+ citizen's EPF relief).
        $bonus = $comp->bonus;
        $epfWageExclBonus = max(0.0, round($comp->gross - $bonus - $comp->overtimeAmount, 2));
        $k1 = $this->epf->contribution($epfWageExclBonus, $epfPart, $structure !== null ? $structure->epfSetup() : [])['employee'];
        $kt = max(0.0, round($comp->epfEmployee - $k1, 2));

        return $this->pcbInputsFor(
            $employee, $period, $structure,
            // Spec F8: the part of this month's pay covered by a Payroll Item's yearly
            // exemption cap is out of the PCB base (Y1) and nothing else.
            round(max(0.0, $comp->gross - $bonus - $exemptThisMonth), 2),
            $k1, $bonus, $kt,
            $category,
        );
    }

    /**
     * The PcbInputs for one employee and month once the four money figures are known:
     * Y1/K1 (this month's normal remuneration and its EPF) and Yt/Kt (this month's
     * additional remuneration and its EPF). Split out of buildPcbInputs() so a bonus run
     * — whose Y1 comes from the monthly payslip rather than from its own payslip — reuses
     * the same year-to-date, relief and category wiring instead of a second copy of it.
     */
    private function pcbInputsFor(Employee $employee, string $period, ?SalaryStructure $structure, float $y1, float $k1, float $yt, float $kt, ?int $category = null): PcbInputs
    {
        $category ??= PcbCalculator::categoryFor($employee, $structure);
        $ytd = $this->pcbYtd->forPeriod($employee, $period);
        $n = 12 - (int) substr($period, 5, 2);

        return new PcbInputs(
            category: $category,
            // ponytail: residence for Malaysian tax is about days physically present in
            // the country (and a 182-day-or-more foreign contract counts as resident),
            // not nationality/passport — there's no "days in Malaysia" column on
            // SalaryStructure to derive this faithfully. Defaulting every employee to
            // resident (the common case, and the side that under-withholds rather than
            // over-withholds a genuine resident) until that data exists; do not flip
            // this to the 30% non-resident path off `nationality` alone.
            isResident: true,
            ytdGrossY: $ytd['grossY'],
            ytdEpfK: $ytd['epfK'],
            currentGrossY1: $y1,
            currentEpfK1: $k1,
            monthsRemainingAfterCurrent: $n,
            ytdZakatZ: $ytd['zakatZ'],
            ytdMtdPaidX: $ytd['mtdPaidX'],
            // $structure is genuinely nullable — Larastan false-positives
            // "nullsafe.neverNull" on ?-> below, so these are written as explicit null
            // checks to sidestep that rather than silence it.
            // Spec F8: zakat deducted from pay plus zakat the employee declared on TP1
            // (paid straight to Pusat Zakat, so it never appears as a payslip deduction).
            currentZakat: round((float) (($structure !== null ? $structure->zakat_monthly : null) ?? 0) + $ytd['currentZakat'], 2),
            disabledIndividual: (bool) (($structure !== null ? $structure->disabled_self : null) ?? false),
            // No spouse relief at all for category 1 (single) — see PcbCalculator::reliefs().
            disabledSpouse: $category !== 1 && (bool) (($structure !== null ? $structure->disabled_spouse : null) ?? false),
            qualifyingChildren: (int) (($structure !== null ? $structure->children_relief_count : null) ?? 0),
            ytdOptionalDeductions: $ytd['optionalDeductions'],
            currentOptionalDeductions: $ytd['currentOptionalDeductions'],
            currentAdditionalGrossYt: $yt,
            currentAdditionalEpfKt: $kt,
            // The run's period year, never today's date: a December 2026 run re-processed
            // in January 2027 keeps the 2026 rules, and its ∑Y/X/n above are 2026 too.
            // ponytail: ITA s.25(1) (spec p.17 note) taxes pay in the year it is received,
            // so December pay dated into January is strictly 2027 income. The whole PCB
            // year (∑Y, n, CP39, EA) follows the period here; Payroll Process warns when
            // the pay date falls in a later year than the period.
            taxYear: (int) substr($period, 0, 4),
        );
    }

    /**
     * Spec F8: how much of this month's earnings falls under a Payroll Item's yearly
     * tax-exempt cap. Only the PCB base moves — the EPF and PERKESO wage bases are
     * separate statutory concepts and are deliberately left alone.
     *
     * @param  array<int, array{item: ?PayrollItem, amount: float}>  $earningLines
     */
    private function exemptThisMonth(Employee $employee, string $period, array $earningLines): float
    {
        $exempt = 0.0;
        foreach ($earningLines as $line) {
            $item = $line['item'];
            if ($item === null || $item->pcb_exempt_cap_yearly === null || ! $item->pcb_taxable) {
                continue;
            }
            $amount = round($line['amount'], 2);
            $taxable = ExemptionCap::taxableThisMonth($amount, $this->pcbYtd->exemptUsed($employee, $period, $item), $item->pcb_exempt_cap_yearly);
            $exempt += max(0.0, $amount - $taxable);
        }

        return round($exempt, 2);
    }

    /** Route-model binding resolves before the tenant scope is active — assert explicitly. */
    private function assertTenant(Payslip|PayrollRun $model): void
    {
        abort_unless($model->tenant_id === app(CurrentTenant::class)->id(), 403);
    }

    private function recalcTotals(PayrollRun $run): void
    {
        $payslips = $run->payslips()->get();
        // totals is a computed cache column excluded from $fillable — set it directly.
        $run->forceFill(['totals' => [
            'headcount' => $payslips->count(),
            'gross' => round((float) $payslips->sum('gross'), 2),
            'deductions' => round((float) $payslips->sum('total_deductions'), 2),
            'net' => round((float) $payslips->sum('net_pay'), 2),
            'employer_cost' => round((float) $payslips->sum('employer_cost'), 2),
        ]])->save();
    }

    // ── Payroll item catalogue ──────────────────────────────────────

    /**
     * Merge PayrollCalculator's flag-derived-wage-base inputs onto $inputs: one entry per
     * basic/allowance-total/bonus/addition line (amounts already known), plus overtime's
     * flags separately (its amount is only known once the calculator computes it). Every
     * tenant is seeded with the catalogue (PayrollItem::seedFor), but this still tolerates
     * a missing item — falling back to PayrollItem::SYSTEM_ITEMS, the one definition of
     * the statutory flags, rather than crashing.
     */
    private function withWageBaseFlags(array $inputs, Collection $catalog): array
    {
        $flagsFor = function (string $code) use ($catalog): array {
            $item = $catalog->get($code);
            [, , , $defaultEpf, $defaultPerkeso] = PayrollItem::SYSTEM_ITEMS[$code];

            return [
                'epf_liable' => $item ? (bool) $item->epf_liable : $defaultEpf,
                'perkeso_liable' => $item ? (bool) $item->perkeso_liable : $defaultPerkeso,
                // Spec F7: the levy's wage base is basic pay plus fixed allowances.
                'hrdf_liable' => $item ? (bool) $item->hrdf_liable : in_array($code, ['basic-salary', 'fixed-allowance'], true),
            ];
        };

        $lines = [
            ['amount' => $inputs['basic'] ?? 0, ...$flagsFor('basic-salary')],
            ['amount' => $inputs['bonus'] ?? 0, ...$flagsFor('bonus')],
        ];
        if (isset($inputs['fixed_earning_lines'])) {
            // Per-Fixed-Transaction-item flags (createRun, or updatePayslip when the
            // payslip already has fixed-transaction-sourced lines) — each transaction's
            // own Payroll Item drives the wage base, not one lumped Fixed Allowance flag.
            array_push($lines, ...$inputs['fixed_earning_lines']);
        } else {
            // Fallback for payslips predating Fixed Transactions (or an edit where the
            // payslip has none): the single lumped Fixed Allowance flag against
            // allowances_total — the exact pre-Fixed-Transaction behaviour.
            $lines[] = ['amount' => $inputs['allowances_total'] ?? 0, ...$flagsFor('fixed-allowance')];
        }
        $additionFlags = $flagsFor('other-addition');
        foreach (($inputs['additions'] ?? []) as $addition) {
            $lines[] = ['amount' => $addition['amount'] ?? 0, ...$additionFlags];
        }

        $inputs['lines'] = $lines;
        $inputs['overtime_flags'] = $flagsFor('overtime');

        return $inputs;
    }

    /** Attributes for one PayslipLine row; payroll_item_id is null if the tenant has no matching catalogue item. */
    private function lineAttrs(Collection $catalog, string $code, string $name, string $type, float $amount, ?float $quantity, string $source, int $sortOrder): array
    {
        return [
            'payroll_item_id' => $catalog->get($code)?->id,
            'name' => $name,
            'type' => $type,
            'amount' => round($amount, 2),
            'quantity' => $quantity,
            'source' => $source,
            'sort_order' => $sortOrder,
        ];
    }

    /** Same as lineAttrs(), but for a Fixed/Individual Transaction whose Payroll Item is already resolved. */
    private function lineAttrsForItem(PayrollItem $item, float $amount, string $source, int $sortOrder, ?string $remark = null): array
    {
        return [
            'payroll_item_id' => $item->id,
            'name' => $item->name,
            'type' => $item->type,
            'amount' => round($amount, 2),
            'quantity' => null,
            'source' => $source,
            'remark' => $remark,
            'sort_order' => $sortOrder,
        ];
    }

    /**
     * Attributes for this payslip's Individual Transaction lines — one per resolved
     * {item, amount, remark} row (individualTransactionLinesForPeriod()), source 'individual'.
     *
     * Typed as iterable, not Collection, purely to sidestep Collection's TValue being
     * invariant — passing the Collection individualTransactionLinesForPeriod() returns into a
     * Collection-typed param here fails PHPStan's invariance check even though the
     * array shape is identical; iterable doesn't have that restriction and this
     * function only ever foreach()es the argument.
     *
     * @param  iterable<int, array{item: PayrollItem, amount: float, remark: ?string}>  $individualLines
     */
    private function individualLineAttrs(iterable $individualLines, int $sort): array
    {
        $lines = [];
        foreach ($individualLines as $line) {
            $lines[] = $this->lineAttrsForItem($line['item'], $line['amount'], 'individual', $sort++, $line['remark']);
        }

        return $lines;
    }

    /**
     * The variable lines a payslip edit can change: overtime, bonus, free-form additions,
     * the unpaid-leave deduction, and free-form other-deductions. Zero-amount lines are
     * skipped, matching the existing "additions"/"other_deductions" convention of dropping
     * blank rows.
     *
     * Overtime writes ONE line per rate group ($comp->overtimeGroups) — "Overtime 1.5×"
     * and "Overtime 3×" as separate lines, each with its own raw hours as quantity and
     * its own amount — rather than one lumped figure. That per-rate breakdown is exactly
     * what an employee needs to check their own payslip, and it is what keeps the pulled
     * figure and the override field in the same unit (see the report this fixes).
     */
    private function variableLineAttrs(PayslipComputation $comp, Collection $catalog, int $sort): array
    {
        $lines = [];
        foreach ($comp->overtimeGroups as $group) {
            $mult = rtrim(rtrim(number_format($group['multiplier'], 2), '0'), '.');
            $lines[] = $this->lineAttrs($catalog, 'overtime', "Overtime {$mult}×", 'earning', $group['amount'], $group['hours'], 'overtime', $sort++);
        }
        if ($comp->bonus > 0) {
            $lines[] = $this->lineAttrs($catalog, 'bonus', 'Bonus', 'earning', $comp->bonus, null, 'manual', $sort++);
        }
        foreach ($comp->additions as $addition) {
            $lines[] = $this->lineAttrs($catalog, 'other-addition', $addition['name'], 'earning', $addition['amount'], null, 'manual', $sort++);
        }
        if ($comp->unpaidDeduction > 0) {
            $lines[] = $this->lineAttrs($catalog, 'unpaid-leave-deduction', 'Unpaid Leave Deduction', 'deduction', $comp->unpaidDeduction, $comp->unpaidDays, 'leave', $sort++);
        }
        foreach ($comp->otherDeductions as $deduction) {
            $lines[] = $this->lineAttrs($catalog, 'other-deduction', $deduction['name'], 'deduction', $deduction['amount'], null, 'manual', $sort++);
        }
        if ($comp->midMonthAdvance > 0) {
            $lines[] = $this->lineAttrs($catalog, 'mid-month-advance', 'Mid-month advance', 'deduction', $comp->midMonthAdvance, null, 'manual', $sort++);
        }

        return $lines;
    }

    /**
     * Full itemisation at run creation: salary/Fixed Transaction/claim lines (fixed for
     * this payslip's life) + the variable ones. $ftLines is this employee's resolved
     * Fixed Transactions for the period — see fixedTransactionLines() — each written
     * against its own Payroll Item, earning or deduction, source 'fixed-transaction' so
     * a later payslip edit (refreshVariableLines) never touches or deletes it.
     */
    private function writePayslipLines(Payslip $payslip, PayslipComputation $comp, Collection $ftLines, Collection $itLines, Collection $catalog): void
    {
        $sort = 0;
        $lines = [
            $this->lineAttrs($catalog, 'basic-salary', 'Basic Salary', 'earning', $comp->basic, null, 'salary', $sort++),
        ];
        foreach ($ftLines as $ftLine) {
            $lines[] = $this->lineAttrsForItem($ftLine['item'], $ftLine['amount'], 'fixed-transaction', $sort++);
        }
        if ($comp->claimsReimbursement > 0) {
            $lines[] = $this->lineAttrs($catalog, 'claim-reimbursement', 'Claim Reimbursement', 'earning', $comp->claimsReimbursement, null, 'claim', $sort++);
        }
        $variableLines = $this->variableLineAttrs($comp, $catalog, $sort);
        $lines = array_merge($lines, $variableLines, $this->individualLineAttrs($itLines, $sort + count($variableLines)));

        $payslip->lines()->createMany($lines);
    }

    /**
     * A payslip edit only ever touches overtime/bonus/additions/unpaid-leave/other-
     * deductions/Individual Transactions — basic, allowances and the claim reimbursement
     * "stay as generated" (see updatePayslip's comment). Rebuilding those from the live
     * SalaryStructure here would drift from the payslip's own stored figures if HR edited
     * the structure after the run was created, so only the variable-source lines are
     * replaced.
     *
     * Typed as iterable, not Collection, for the same TValue-invariance reason noted on
     * individualLineAttrs() — this only ever passes the argument through to that method.
     *
     * @param  iterable<int, array{item: PayrollItem, amount: float, remark: ?string}>  $individualLines
     */
    private function refreshVariableLines(Payslip $payslip, PayslipComputation $comp, iterable $individualLines, Collection $catalog): void
    {
        $payslip->lines()->whereIn('source', ['overtime', 'manual', 'leave', 'individual'])->delete();
        $nextSort = (int) ($payslip->lines()->max('sort_order') ?? -1) + 1;
        $variableLines = $this->variableLineAttrs($comp, $catalog, $nextSort);
        $lines = array_merge($variableLines, $this->individualLineAttrs($individualLines, $nextSort + count($variableLines)));
        $payslip->lines()->createMany($lines);
    }

    public function updateItem(Request $request, PayrollItem $item): RedirectResponse
    {
        $this->authorizeAdmin($request);
        abort_unless($item->tenant_id === app(CurrentTenant::class)->id(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'name_ms' => ['nullable', 'string', 'max:80'],
            'epf_liable' => ['boolean'],
            'perkeso_liable' => ['boolean'],
            'prorate_on_incomplete_month' => ['boolean'],
            'hrdf_liable' => ['boolean'],
            'pcb_taxable' => ['boolean'],
            'active' => ['boolean'],
        ]);

        $item->update([
            'name' => $data['name'],
            'name_ms' => $data['name_ms'] ?? null,
            'epf_liable' => $request->boolean('epf_liable'),
            'perkeso_liable' => $request->boolean('perkeso_liable'),
            'prorate_on_incomplete_month' => $request->boolean('prorate_on_incomplete_month'),
            'hrdf_liable' => $request->boolean('hrdf_liable'),
            'pcb_taxable' => $request->boolean('pcb_taxable'),
            'active' => $request->boolean('active'),
        ]);

        AuditLog::record('Updated payroll item', $item->name);

        return back()->with('ok', 'Payroll item "'.$item->name.'" saved.');
    }

    public function destroyItem(Request $request, PayrollItem $item): RedirectResponse
    {
        $this->authorizeAdmin($request);
        abort_unless($item->tenant_id === app(CurrentTenant::class)->id(), 403);
        abort_if($item->is_system, 422, 'System payroll items cannot be deleted.');

        $item->delete();
        AuditLog::record('Deleted payroll item', $item->name);

        return back()->with('ok', 'Payroll item "'.$item->name.'" deleted.');
    }
}
