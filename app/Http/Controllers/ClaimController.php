<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RoutesApprovalsByReportingLine;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Employee;
use App\Models\Payslip;
use App\Services\FeatureManager;
use App\Support\AttachmentName;
use App\Support\ClaimLedger;
use App\Support\ClaimPayroll;
use App\Support\Features;
use App\Tenancy\CurrentTenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClaimController extends Controller
{
    use RoutesApprovalsByReportingLine;

    /** The private disk claim receipts live on. */
    private const RECEIPT_DISK = 'local';

    public function store(Request $request): RedirectResponse
    {
        // Normally the acting user's own record; HR may file for someone else (see
        // requesterFor()). The medical cap is the requester's, and so is the route.
        $employee = $this->requesterFor($request);
        abort_unless($employee !== null, 403, 'No employee profile in this workspace.');
        $filedById = $this->filedByIdFor($request, $employee);

        $data = $request->validate([
            'type' => ['required', 'in:mileage,medical,expense,travel,other'],
            'title' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'date' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
            'vehicle' => ['required_if:type,mileage', 'nullable', 'in:'.implode(',', array_keys(Claim::MILEAGE_RATES))],
            'distance_km' => ['required_if:type,mileage', 'nullable', 'numeric', 'min:0.1', 'max:100000'],
            'trip_from' => ['required_if:type,mileage', 'nullable', 'string', 'max:120'],
            'trip_to' => ['required_if:type,mileage', 'nullable', 'string', 'max:120'],
            'toll' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'parking' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        // Mileage is worked out here from distance × the vehicle's rate, plus toll and
        // parking, never taken from the form. Other types carry no trip at all.
        $trip = ['vehicle' => null, 'distance_km' => null, 'trip_from' => null, 'trip_to' => null, 'toll' => null, 'parking' => null, 'mileage_rate' => null];
        if ($data['type'] === 'mileage') {
            $trip = [
                'vehicle' => $data['vehicle'],
                'distance_km' => round((float) $data['distance_km'], 1),
                'trip_from' => $data['trip_from'],
                'trip_to' => $data['trip_to'],
                'toll' => round((float) ($data['toll'] ?? 0), 2),
                'parking' => round((float) ($data['parking'] ?? 0), 2),
            ];
            // Priced at today's rate, and the rate is kept so a later change never reprices it.
            $trip['mileage_rate'] = Claim::currentMileageRates(app(CurrentTenant::class)->get())[$trip['vehicle']];
            $data['amount'] = round(round($trip['distance_km'] * $trip['mileage_rate'], 2) + $trip['toll'] + $trip['parking'], 2);
        }

        // Medical waits for confirmation, for the person the claim is for (Employee::medicalClaimRefusal).
        $notOpen = $data['type'] === 'medical' ? $employee->medicalClaimRefusal($data['date']) : null;
        if ($notOpen !== null) {
            throw ValidationException::withMessages([$employee->status === 'probation' ? 'type' : 'date' => $notOpen[app()->isLocale('ms') ? 'ms' : 'en']]);
        }

        // After the last receipt date staff use the medical panel. Goes by the receipt date, so
        // a receipt dated up to the last day can still be sent afterwards.
        $medicalLast = Claim::medicalLastDate(app(CurrentTenant::class)->get());
        if ($data['type'] === 'medical' && $medicalLast !== null && Carbon::parse($data['date'])->toDateString() > $medicalLast) {
            $last = Carbon::parse($medicalLast);
            throw ValidationException::withMessages([
                'date' => app()->isLocale('ms')
                    ? 'Tuntutan perubatan hanya untuk resit sehingga '.$last->format('d/m/Y').'. Mulai '.$last->copy()->addDay()->format('d/m/Y').', guna panel perubatan.'
                    : 'Medical claims are only for receipts up to '.$last->format('d/m/Y').'. From '.$last->copy()->addDay()->format('d/m/Y').', use the medical panel.',
            ]);
        }

        // Medical claims share an annual reimbursement ceiling per employee, counted by
        // expense-date year across all non-rejected claims (and the take-on medical the
        // old system already paid). Reject anything that would push it past the cap.
        if ($data['type'] === 'medical') {
            $cap = (float) app(FeatureManager::class)->value(app(CurrentTenant::class)->get(), 'claims.medical_cap');
            $year = Carbon::parse($data['date'])->year;
            $usedThisYear = $employee->medicalClaimedIn($year);

            if ($usedThisYear + (float) $data['amount'] > $cap) {
                $remaining = max(0, $cap - $usedThisYear);
                throw ValidationException::withMessages([
                    'amount' => app()->isLocale('ms')
                        ? 'Tuntutan perubatan dihadkan RM '.number_format($cap, 2).' setahun. Baki RM '.number_format($remaining, 2).' untuk '.$year.'.'
                        : 'Medical claims are capped at RM '.number_format($cap, 2).' per year. RM '
                            .number_format($remaining, 2).' left for '.$year.'.',
                ]);
            }
        }

        // Every claim needs proof of spend: a receipt or supporting document is required
        // regardless of type.
        $request->validate([
            'receipt' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:8192'],
        ], [
            // SetLocale has already followed the EN|BM switch, so the toast reads in the screen's language.
            'receipt.required' => app()->isLocale('ms')
                ? 'Setiap tuntutan perlu ada resit atau dokumen sokongan. Lampirkan di langkah 3, kemudian hantar semula.'
                : 'Every claim needs a receipt or supporting document. Attach it in step 3, then submit again.',
        ]);

        $receiptPath = null;
        $receiptName = null;
        if ($file = $request->file('receipt')) {
            $receiptPath = $file->store('claim-receipts', self::RECEIPT_DISK);
            abort_unless($receiptPath !== false, 500, 'Receipt could not be stored.');
            $receiptName = $file->getClientOriginalName();
        }

        $claim = $employee->claims()->create([
            'type' => $data['type'],
            'title' => $data['title'],
            'amount' => $data['amount'],
            ...$trip,
            'date' => $data['date'],
            'reason' => $data['reason'] ?? null,
            'receipt_path' => $receiptPath,
            'receipt_name' => $receiptName,
            'filed_by_id' => $filedById,
            ...$this->openingStatusColumns($request, $employee),
        ]);

        $body = $data['title'].' · RM '.number_format((float) $data['amount'], 2);
        if ($filedById) {
            AuditLog::record('Filed claim on behalf', $employee->name.' · '.$body);
        }

        if ($this->skipsVerification($request, $employee)) {
            // Nobody sits above a final-approval-tier requester: no verify step, straight to
            // final approval.
            $this->notifyManagementToApprove(
                $claim->tenant_id,
                'Claim awaiting final approval',
                $employee->name.' · '.$body,
                route('app.screen', 'approvals-claims'),
            );
        } else {
            // Step 1 of the gate: routed to the immediate superior (org chart) to verify.
            $this->notifyManagerToVerify(
                $employee,
                'Claim awaiting your verification',
                $body,
                route('app.screen', 'approvals-claims'),
            );
        }

        if (app()->isLocale('ms')) {
            return back()->with('ok', 'Tuntutan RM '.number_format((float) $data['amount'], 2).' dihantar'.($filedById ? ' untuk '.$employee->name : '').'.');
        }
        $for = $filedById ? ' for '.$employee->name : '';

        return back()->with('ok', 'Claim submitted'.$for.' for RM '.number_format((float) $data['amount'], 2).'.');
    }

    /** Step 1: the immediate superior verifies, moving the claim on to management. */
    public function verify(Request $request, Claim $claim): RedirectResponse
    {
        $this->assertVerifier($request, $claim->employee, $claim->tenant_id);
        abort_unless($claim->status === 'submitted', 422, 'Only submitted claims can be verified.');

        // Atomic compare-and-set: two concurrent verifies both pass the check above, but
        // only one flips submitted→verified — the loser skips the duplicate audit + notify.
        $flipped = Claim::whereKey($claim->id)->where('status', 'submitted')->update([
            'status' => 'verified',
            'verified_by_id' => $request->attributes->get('employee')?->id,
            'verified_at' => now(),
        ]);
        if ($flipped === 0) {
            return back()->with('ok', app()->isLocale('ms') ? 'Tuntutan '.$claim->employee->name.' disahkan.' : 'Claim verified for '.$claim->employee->name.'.');
        }

        AuditLog::record('Verified claim', $claim->employee->name.' · RM '.number_format($claim->amount, 2));
        $this->notifyManagementToApprove(
            $claim->tenant_id,
            'Claim awaiting approval',
            $claim->employee->name.' · '.$claim->title.' · RM '.number_format($claim->amount, 2).' — verified',
            route('app.screen', 'approvals-claims'),
        );
        AppNotification::send(
            $claim->employee->user_id,
            'Claim verified',
            $claim->title.' was verified and is awaiting final approval',
            route('app.screen', 'claims'),
        );

        return back()->with('ok', app()->isLocale('ms')
            ? 'Tuntutan '.$claim->employee->name.' disahkan. Dihantar kepada pengurusan untuk kelulusan.'
            : 'Claim verified for '.$claim->employee->name.'. Sent to management for approval.');
    }

    /** Step 2: management gives final approval. */
    public function approve(Request $request, Claim $claim): RedirectResponse
    {
        $this->assertApprover($request, $claim->employee, $claim->tenant_id, $claim->verified_by_id, $claim->filed_by_id);
        $this->assertApprovableStage($request, $claim, 'A claim must be verified by the immediate superior before approval.');

        // Compare-and-set so two concurrent approves don't double-audit / double-notify.
        // Matches the stage just checked, so a claim verified meanwhile is not approved blind.
        $flipped = Claim::whereKey($claim->id)->where('status', $claim->status)->update([
            'status' => 'approved',
            'approved_by_id' => $request->attributes->get('employee')?->id,
            'approved_at' => now(),
        ]);
        if ($flipped === 0) {
            return back()->with('ok', app()->isLocale('ms') ? 'Tuntutan '.$claim->employee->name.' diluluskan.' : 'Claim approved for '.$claim->employee->name.'.');
        }

        AuditLog::record(
            $claim->status === 'submitted' ? 'Approved claim without verification (manager did not verify in time)' : 'Approved claim',
            $claim->employee->name.' · RM '.number_format($claim->amount, 2),
        );
        AppNotification::send(
            $claim->employee->user_id,
            'Claim approved',
            $claim->title.' · RM '.number_format($claim->amount, 2),
            route('app.screen', 'claims'),
        );

        return back()->with('ok', app()->isLocale('ms') ? 'Tuntutan '.$claim->employee->name.' diluluskan.' : 'Claim approved for '.$claim->employee->name.'.');
    }

    /**
     * The claimant withdraws their own claim, before or after approval. Once it has been
     * pulled into a payslip (a draft run's included, or status 'paid' / paid_at stamped)
     * it's locked — payroll has already accounted for it.
     */
    public function cancel(Request $request, Claim $claim): RedirectResponse
    {
        $this->assertSameTenant($claim->tenant_id);
        $actor = $request->attributes->get('employee');
        abort_unless($actor && $actor->id === $claim->employee_id, 403);
        DB::transaction(function () use ($claim) {
            // The same company lock a payroll run takes while it is being created, so the
            // check below sees that run's payslips (or the run waits and skips this claim).
            ClaimPayroll::lockForTenant();
            // A draft run's payslip already reimburses it; cancelling would still pay it out.
            $holding = Payslip::with('payrollRun:id,label')->whereJsonContains('claim_ids', $claim->id)->first();
            abort_if($holding !== null, 422, app()->isLocale('ms')
                ? 'Tuntutan ini sudah masuk gaji '.($holding->payrollRun->label ?? 'semasa').', jadi ia tidak boleh dibatalkan lagi. Sila hubungi HR jika ia perlu dikeluarkan.'
                : 'This claim is already in the '.($holding->payrollRun->label ?? 'current').' payroll, so it can no longer be cancelled. Ask HR if it needs to come out.');

            // Compare-and-set so a cancel can never overtake payroll finalising the claim.
            $flipped = Claim::whereKey($claim->id)
                ->whereIn('status', ['submitted', 'verified', 'approved'])
                ->whereNull('paid_at')
                // An earlier HR correction no longer names the canceller; the audit log keeps it.
                ->update(['status' => 'cancelled', 'hr_changed_by_id' => null, 'hr_changed_at' => null, 'hr_change_reason' => null]);
            abort_if($flipped === 0, 422, app()->isLocale('ms') ? 'Tuntutan yang sudah dibayar tidak boleh dibatalkan.' : 'A claim already paid cannot be cancelled.');
        });

        AuditLog::record('Cancelled claim', $actor->name.' · RM '.number_format($claim->amount, 2));

        return back()->with('ok', app()->isLocale('ms') ? 'Tuntutan dibatalkan.' : 'Claim cancelled.');
    }

    public function reject(Request $request, Claim $claim): RedirectResponse
    {
        $this->assertCanReject($request, $claim);

        // Compare-and-set from either pending state so a double-click doesn't double-notify.
        $flipped = Claim::whereKey($claim->id)->whereIn('status', ['submitted', 'verified'])->update([
            'status' => 'rejected',
            'rejected_by_id' => $request->attributes->get('employee')?->id,
            'rejected_at' => now(),
        ]);
        if ($flipped === 0) {
            return back()->with('ok', app()->isLocale('ms') ? 'Tuntutan '.$claim->employee->name.' ditolak.' : 'Claim rejected for '.$claim->employee->name.'.');
        }

        AuditLog::record('Rejected claim', $claim->employee->name);
        AppNotification::send(
            $claim->employee->user_id,
            'Claim declined',
            $claim->title.' was declined',
            route('app.screen', 'claims'),
        );

        return back()->with('ok', app()->isLocale('ms') ? 'Tuntutan '.$claim->employee->name.' ditolak.' : 'Claim rejected for '.$claim->employee->name.'.');
    }

    /**
     * The All claims ledger as a CSV: the same filters, rows and columns as the screen,
     * every page of it, then the total (rejected and cancelled listed, never added in).
     * Management and HR only, the same people who see the tab; this company's claims only.
     */
    public function export(Request $request): StreamedResponse
    {
        abort_unless($this->hasTenantRole($request, ['management', 'hr']), 403);
        abort_unless(app(FeatureManager::class)->screenAllowed(app(CurrentTenant::class)->get(), 'claims'), 404);

        $ledger = ClaimLedger::build($request);
        $ms = app()->isLocale('ms');
        $l = fn (array $pair) => $pair[$ms ? 1 : 0];
        $monthName = fn (string $ym) => Carbon::createFromFormat('!Y-m', $ym)->locale($ms ? 'ms' : 'en')->translatedFormat('F Y');
        $day = fn (?\DateTimeInterface $d) => $d ? Carbon::instance($d)->locale($ms ? 'ms' : 'en')->translatedFormat('j M Y') : '';
        // A cell starting with = + - @ would run as a formula in Excel; quote it as text.
        $cell = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'".$v : $v;

        $pm = $ledger['filters']['pm'];
        // Say what the total really adds up, which follows ClaimLedger's totals: the three
        // steps only, so never rejected, cancelled or claims no payroll takes.
        $totalNote = match (true) {
            in_array($ledger['filters']['status'], ['rejected', 'cancelled'], true) => $ms ? 'tuntutan ditolak dan dibatalkan tidak dijumlahkan' : 'rejected and cancelled claims are not added up',
            $pm === 'all' => $ms ? 'semua bulan; tidak termasuk yang ditolak, dibatalkan dan yang tiada dalam mana-mana gaji' : 'all months; excludes rejected, cancelled and claims not in any payroll',
            default => $ms ? 'gaji '.$monthName($pm).'; tidak termasuk yang ditolak, dibatalkan dan yang tiada dalam mana-mana gaji'
                : 'the '.$monthName($pm).' payroll; excludes rejected, cancelled and claims not in any payroll',
        };
        AuditLog::record('Exported company claims', ($pm === 'all' ? 'All months' : $pm).' · '.$ledger['list']->count().' claims');

        return response()->streamDownload(function () use ($ledger, $l, $monthName, $day, $cell, $ms, $totalNote) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 mark, so Excel reads Malay names right.
            fputcsv($out, $ms
                ? ['Tarikh tuntutan', 'Pekerja', 'ID staf', 'Jabatan', 'Jenis', 'Tuntutan', 'Resit', 'Jumlah (RM)', 'Diluluskan oleh', 'Bulan gaji', 'Langkah', 'Status', 'Dibayar pada']
                : ['Claim date', 'Employee', 'Staff ID', 'Department', 'Type', 'Claim', 'Receipt', 'Amount (RM)', 'Approved by', 'Payroll month', 'Step', 'Status', 'Paid on'], escape: '');
            foreach ($ledger['list'] as $c) {
                $m = $ledger['meta'][$c->id];
                $who = ClaimLedger::approvedBy($c, $m);
                $st = ClaimLedger::statusLine($c, $m);
                fputcsv($out, array_map($cell, [
                    $c->date->toDateString(),
                    $c->employee->name,
                    $c->employee->staff_id ?? '',
                    $c->employee->department->name ?? '',
                    $l(ClaimLedger::TYPE_NAMES[$c->type]),
                    $c->title,
                    $c->receipt_path ? ($ms ? 'Ya' : 'Yes') : ($ms ? 'Tiada' : 'No'),
                    number_format((float) $c->amount, 2, '.', ''),
                    implode(' · ', array_filter([$l($who['main']), $l($who['sub'])], fn (string $v) => $v !== '')),
                    $m['hasPayroll'] && ! $m['unpaid'] && $m['month'] !== null ? $monthName($m['month']) : '',
                    // The same names as the screen's steps and groups.
                    $l(ClaimLedger::GROUP_NAMES[$m['step']]),
                    // The paid date has its own column, so the status just says Paid.
                    $m['stage'] === 'paid' && ! $m['unpaid'] ? $l(ClaimLedger::STAGE_NAMES['paid'])
                        : implode(' · ', array_filter([$l($st['chip']), $l($st['note']), $l($st['reason'])], fn (string $v) => $v !== '')),
                    $day($m['paidOn']),
                ]), escape: '');
            }
            fputcsv($out, [$ms ? 'JUMLAH' : 'TOTAL', '', '', '', '', '', '', number_format($ledger['totals']['amount'], 2, '.', ''), '', '', '', $totalNote, ''], escape: '');
            fclose($out);
        }, 'company-claims-'.$pm.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Stream a claim receipt through an auth-gated action (never a public URL).
     * Receipts can carry personal/financial detail: only the claimant, their immediate
     * superior (the verifier) and management/HR (directors included) may view.
     */
    public function receipt(Request $request, Claim $claim): StreamedResponse
    {
        $this->assertSameTenant($claim->tenant_id);
        abort_unless($claim->receipt_path, 404);

        /** @var Employee|null $actor */
        $actor = $request->attributes->get('employee');

        $isOwner = $actor && $actor->id === $claim->employee_id;
        $isSuperior = $actor && $claim->employee?->reports_to_id === $actor->id;
        // hasTenantRole, not a plain in_array: a director counts as management.
        $isPrivileged = $this->hasTenantRole($request, ['management', 'hr']);

        abort_unless($isOwner || $isSuperior || $isPrivileged, 403);
        abort_unless(Storage::disk(self::RECEIPT_DISK)->exists($claim->receipt_path), 404);

        return Storage::disk(self::RECEIPT_DISK)->download(
            $claim->receipt_path,
            AttachmentName::build(
                $claim->employee?->name,
                'claim',
                $claim->id,
                $claim->receipt_path,
                $claim->date,
            ),
        );
    }

    /**
     * One person's claims for a month (?month=YYYY-MM, default this month) as the
     * Borang Tuntutan Perjalanan PDF. Rejected and cancelled claims are left off.
     * The claimant, their immediate superior, or management/HR (directors included).
     */
    public function form(Request $request, Employee $employee): Response
    {
        $this->assertSameTenant($employee->tenant_id);

        /** @var Employee|null $actor */
        $actor = $request->attributes->get('employee');

        $isOwner = $actor && $actor->id === $employee->id;
        $isSuperior = $actor && $employee->reports_to_id === $actor->id;
        // hasTenantRole, not a plain in_array: a director counts as management.
        $isPrivileged = $this->hasTenantRole($request, ['management', 'hr']);

        abort_unless($isOwner || $isSuperior || $isPrivileged, 403);

        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = Carbon::createFromFormat('!Y-m', $request->query('month', now()->format('Y-m')));

        $claims = $employee->claims()
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->whereBetween('date', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->orderBy('date')->orderBy('id')
            ->get();

        AuditLog::record('Downloaded claim form PDF', $employee->name.' · '.$month->format('Y-m'));

        return Pdf::loadView('pdf.claim-form', [
            'employee' => $employee->loadMissing('department'),
            'claims' => $claims,
            'month' => $month,
            'rates' => Claim::currentMileageRates(app(CurrentTenant::class)->get()),
        ])->setPaper('a4', 'landscape')
            ->download('borang-tuntutan-'.($employee->staff_id ?: $employee->id).'-'.$month->format('Y-m').'.pdf');
    }

    /** Claims Settings keys, in the order the page shows them. */
    private const SETTING_KEYS = ['claims.cutoff_day', 'claims.medical_cap', 'claims.medical_last_date', 'claims.mileage_rate_car', 'claims.mileage_rate_motorcycle'];

    /**
     * The Claims Settings page: each setting with its value, limits and lock state, plus
     * what the cut-off means in real dates this month. AppController gates the screen.
     *
     * @return array<string, mixed>
     */
    public function settingsData(): array
    {
        $tenant = app(CurrentTenant::class)->get();
        $features = app(FeatureManager::class);

        $settings = [];
        foreach (self::SETTING_KEYS as $key) {
            $meta = Features::meta($key);
            $settings[$key] = [
                'value' => $features->value($tenant, $key),
                'locked' => $features->platformLocked($key),
                'min' => $meta['min'] ?? null,
                'max' => $meta['max'] ?? null,
            ];
        }

        return ['claimSettings' => $settings];
    }

    /**
     * Save the Claims Settings page. Management and HR of this company only; a locked
     * setting is refused, never quietly kept. Writes this tenant's overrides and nothing else.
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        abort_unless($this->hasTenantRole($request, ['management', 'hr']), 403);
        $tenant = app(CurrentTenant::class)->get();
        abort_unless(app(FeatureManager::class)->screenAllowed($tenant, 'claims-settings'), 404);
        $features = app(FeatureManager::class);

        $rules = [];
        foreach (self::SETTING_KEYS as $key) {
            $meta = Features::meta($key);
            $field = str_replace('.', '_', $key);
            $rules[$field] = match ($meta['type'] === 'date' ? 'date' : $key) {
                'date' => ['nullable', 'date_format:Y-m-d'],
                'claims.cutoff_day' => ['required', 'integer', 'between:'.$meta['min'].','.$meta['max']],
                default => ['required', 'numeric', 'decimal:0,2', 'between:'.$meta['min'].','.$meta['max']],
            };
        }
        $data = $request->validate($rules);

        $changes = [];
        foreach (self::SETTING_KEYS as $key) {
            // A field left out of the post (an old form) keeps its value; an empty date clears it.
            if (! array_key_exists(str_replace('.', '_', $key), $data)) {
                continue;
            }
            $raw = $data[str_replace('.', '_', $key)];
            $isDate = Features::meta($key)['type'] === 'date';
            $new = match (true) {
                $isDate => (string) $raw,
                $key === 'claims.cutoff_day' => (int) $raw,
                default => round((float) $raw, 2),
            };
            $old = $features->value($tenant, $key);
            if ($isDate ? (string) $old === $new : (float) $old === (float) $new) {
                continue;
            }
            if ($features->platformLocked($key)) {
                throw ValidationException::withMessages([str_replace('.', '_', $key) => app()->isLocale('ms') ? 'Tetapan ini dikunci oleh platform.' : 'This setting is locked by the platform.']);
            }
            $changes[$key] = [$old, $new];
        }

        foreach ($changes as $key => [$old, $new]) {
            $features->setTenant($tenant, $key, $new);
            AuditLog::record('Updated claims setting', Features::label($key).': '.($old ?: '-').' → '.($new ?: '-'));
        }

        return redirect()->route('app.screen', 'claims-settings')->with('ok', app()->isLocale('ms') ? 'Tetapan tuntutan disimpan.' : 'Claims settings saved.');
    }
}
