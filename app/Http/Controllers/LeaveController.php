<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RoutesApprovalsByReportingLine;
use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveGrant;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveLedger;
use App\Support\AttachmentName;
use App\Timesheet\WeekReconciler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeaveController extends Controller
{
    use RoutesApprovalsByReportingLine;

    /** The private disk leave supporting documents (MCs, maternity letters) live on. */
    private const ATTACHMENT_DISK = 'local';

    public function store(Request $request): RedirectResponse
    {
        // Normally the acting user's own record; HR may file for someone else (see
        // requesterFor()). Every rule below — eligibility, balance, notice — is checked
        // against the person the leave is FOR, and the route follows their reporting line.
        $employee = $this->requesterFor($request);
        abort_unless($employee !== null, 403, 'No employee profile in this workspace.');
        $filedById = $this->filedByIdFor($request, $employee);
        $ms = app()->isLocale('ms');

        $data = $request->validate([
            'leave_type_id' => ['required', 'integer'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'half_day_period' => ['nullable', 'in:am,pm'],
            // Mandatory: the verifier and the approver both decide on this sentence, and
            // an empty one sent the request back down the line as a question anyway.
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required' => $ms ? 'Nyatakan sebab anda perlukan cuti ini — pengurus anda akan membacanya.' : 'Say why you need this leave — your manager reads it.',
        ]);

        // A half day only makes sense on a single full working day: you cannot take "the
        // morning off" across a range, and a weekend or public holiday is at most a half
        // day already (the TOT Saturday) or not a working day at all. Reject rather than
        // silently ignore the marker.
        $isHalfDay = ($data['half_day_period'] ?? null) !== null;
        if ($isHalfDay && ! Carbon::parse($data['date_from'])->isSameDay(Carbon::parse($data['date_to']))) {
            return back()->withInput()->withErrors([
                'half_day_period' => $ms ? 'Cuti separuh hari mesti bermula dan berakhir pada hari yang sama.' : 'Half day leave must start and end on the same day.',
            ]);
        }
        if ($isHalfDay && LeaveRequest::countDays(Carbon::parse($data['date_from']), Carbon::parse($data['date_from'])) !== 1.0) {
            return back()->withInput()->withErrors([
                'half_day_period' => $ms ? 'Cuti separuh hari hanya untuk hari bekerja penuh, bukan hujung minggu atau cuti umum.' : 'Half day leave is only for a full working day, not a weekend or public holiday.',
            ]);
        }

        // LeaveType is tenant-scoped; this also rejects ids from other tenants.
        $type = LeaveType::find($data['leave_type_id']);
        abort_unless($type, 422);

        // Eligibility: HR ticks which types apply to each person on Leave Setup, stored as
        // the presence of a balance row. A type carrying its own quota that this person has
        // no row for is not theirs to take (an intern gets no annual leave). Types with no
        // quota at all (Unpaid) are open to everyone, so they are never gated here. Nor is
        // a type that spends someone else's quota (Emergency off Annual): staff on
        // probation and interns hold no Annual row, and an emergency is still an emergency
        // — the absence stands, it just gets approved as unpaid (see applyApproval).
        $balanceTypeId = $type->effectiveBalanceTypeId();
        $quotaType = $balanceTypeId === $type->id ? $type : LeaveType::find($balanceTypeId);
        // A granted type (Replacement) carries no yearly entitlement — its quota is
        // whatever HR has granted — so the entitlement test alone would let everyone in.
        // Its balance row is created by the first grant, so "no row" means "no quota
        // granted", which is exactly the same "not yours to take" the entitlement types
        // express by the absence of a row.
        if ($type->deducts_from_leave_type_id === null && $quotaType
            && ($quotaType->entitlement > 0 || $quotaType->serviceTiers() !== [] || $quotaType->is_hr_granted_only
                || $quotaType->accrues() || LeaveBalance::where('employee_id', $employee->id)->where('leave_type_id', $quotaType->id)->exists())
            && ! LeaveLedger::isEligible($employee, $quotaType)) {
            return back()->withInput()->withErrors([
                'leave_type_id' => $ms ? LeaveType::malayName($type->name).' tidak terpakai untuk anda. Sila hubungi HR jika anda rasa ia sepatutnya terpakai.' : $type->name.' leave does not apply to you. Ask HR if you think it should.',
            ]);
        }

        // Planned leave (e.g. Annual) must be applied for a set number of days ahead.
        // Unplanned/emergency leave is the escape hatch and bypasses the notice rule.
        if (! $type->is_unplanned && $type->min_notice_days > 0) {
            $earliest = Carbon::today()->addDays($type->min_notice_days);
            if (Carbon::parse($data['date_from'])->lt($earliest)) {
                return back()->withInput()->withErrors([
                    'date_from' => $ms
                        ? LeaveType::malayName($type->name).' mesti dimohon sekurang-kurangnya '.$type->min_notice_days.' hari lebih awal (mulai '
                            .LeaveLedger::rangeText($earliest, $earliest, 'ms').'). Untuk ketiadaan yang tidak dirancang, guna cuti kecemasan.'
                        : $type->name.' leave must be applied for at least '.$type->min_notice_days
                        .' day'.($type->min_notice_days > 1 ? 's' : '').' in advance (from '.$earliest->format('j M').'). '
                        .'For an unplanned absence, use Emergency leave.',
                ]);
            }
        }

        // Types like sick/medical, hospitalisation and maternity legally need a
        // supporting document (Employment Act 1955). Demand the file for those, and
        // accept an optional one for the rest.
        $request->validate([
            'attachment' => [$type->requires_attachment ? 'required' : 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:8192'],
        ], [
            'attachment.required' => $ms ? LeaveType::malayName($type->name).' memerlukan dokumen sokongan (cth. sijil cuti sakit).' : $type->name.' leave needs a supporting document (e.g. medical certificate).',
        ]);

        // A half day counts as 0.5; otherwise the inclusive whole-day span, with Unijaya's
        // TOT Saturday (first Saturday of the month) counted as 0.5 like everywhere else it
        // appears. `days` flows straight into the balance decrement at approval, so this is
        // the only place the 0.5 originates.
        $days = $isHalfDay ? 0.5 : LeaveRequest::countDays(Carbon::parse($data['date_from']), Carbon::parse($data['date_to']), $type->counts_calendar_days);

        $attachmentPath = null;
        $attachmentName = null;
        if ($file = $request->file('attachment')) {
            $attachmentPath = $file->store('leave-attachments', self::ATTACHMENT_DISK);
            abort_unless($attachmentPath !== false, 500, 'Attachment could not be stored.');
            $attachmentName = $file->getClientOriginalName();
        }

        // tenant_id is auto-filled by the BelongsToTenant trait.
        $leave = $employee->leaveRequests()->make([
            'leave_type_id' => $data['leave_type_id'],
            'date_from' => $data['date_from'],
            'date_to' => $data['date_to'],
            'half_day_period' => $data['half_day_period'] ?? null,
            'days' => $days,
            'reason' => $data['reason'] ?? null,
            'attachment_path' => $attachmentPath,
            'attachment_name' => $attachmentName,
            'filed_by_id' => $filedById,
            ...$this->openingStatusColumns($request, $employee),
        ]);
        $leave->setRelation('employee', $employee);
        $leave->setRelation('leaveType', $type);

        // Every check runs with the person's row locked until the request is saved, so two
        // applications sent at once are checked one after the other and the second sees
        // the first. Each day is checked against its own year's balance, with the days of
        // requests still awaiting a decision counted as spent. Planned leave over the
        // balance is refused; unplanned leave (Emergency) goes in, its uncovered days shown
        // as unpaid.
        $summary = null;
        $refusal = DB::transaction(function () use ($leave, $type, $employee, $days, $data, &$summary): ?array {
            LeaveLedger::lockPerson($employee->id);
            // A retry after a deadlock starts again from an unsaved request.
            if ($leave->exists) {
                $leave->exists = false;
                unset($leave->id);
            }
            $num = fn (float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.');

            // No day is charged twice: the person's own pending or approved leave on any of
            // these dates refuses the request. A morning and an afternoon half day on the
            // same date are the one overlap that is allowed.
            $overlaps = LeaveLedger::overlaps($employee, $leave->date_from, $leave->date_to, $data['half_day_period'] ?? null);
            if ($overlaps !== []) {
                $ms = app()->getLocale() === 'ms';
                $days = collect($overlaps)->map(fn (array $o) => LeaveLedger::rangeText($o['from'], $o['to'], $ms ? 'ms' : 'en'))->unique()->implode(', ');

                return ['date_from', $ms
                    ? ($this->filedOnBehalf($leave) ? $employee->name.' sudah ada' : 'Anda sudah ada').' cuti pada '.$days.'. Tukar tarikh, atau batalkan cuti itu dahulu.'
                    : ($this->filedOnBehalf($leave) ? $employee->name.' already has' : 'You already have').' leave on '.$days.'. Change the dates, or cancel that leave first.'];
            }

            // A granted quota is a hard ceiling. Every other type may overrun its balance
            // and have the excess approved as unpaid (see applyApproval), but replacement
            // days are days already worked: there is no such thing as taking more of them
            // than were earned, so the application is refused here rather than
            // half-approved later. Days awaiting a decision are counted as spent.
            if ($type->is_hr_granted_only) {
                $granted = (float) (LeaveLedger::rowFor($employee, $type, $leave->date_from->year, lock: true)->balance ?? 0);
                $awaiting = (float) $employee->leaveRequests()->where('leave_type_id', $type->id)
                    ->whereIn('status', LeaveLedger::PENDING)->sum('days');
                $left = $granted - $awaiting;

                if ($days > $left) {
                    return ['leave_type_id', app()->isLocale('ms')
                        ? 'Baki '.mb_strtolower(LeaveType::malayName($type->name)).' anda tinggal '.$num($left).' hari'
                            .($awaiting > 0 ? ' (hari yang menunggu keputusan sudah dikira)' : '').'. Minta HR beri lagi.'
                        : 'You have '.$num($left).' day'.($left == 1 ? '' : 's').' of '.$type->name.' quota left'
                            .($awaiting > 0 ? ' (days awaiting a decision are already counted)' : '').'. Ask HR to grant more.'];
                }

                $leave->save();

                return null;
            }

            // A year that is already over is never opened from the rules: without a balance
            // row for it there is nothing to charge those days to.
            $balanceType = LeaveLedger::balanceTypeOf($type);
            if ($balanceType && LeaveLedger::isEligible($employee, $balanceType)) {
                foreach (array_keys(LeaveLedger::daysByYear($leave)) as $year) {
                    if ($year < now()->year && LeaveLedger::rowFor($employee, $balanceType, $year, create: false) === null) {
                        return ['date_from', app()->getLocale() === 'ms'
                            ? 'Tiada baki '.mb_strtolower(LeaveType::malayName($balanceType->name)).' untuk '.$year.', jadi cuti pada '.$year
                                .' tidak boleh dimohon di sini. Sila hubungi HR jika ketiadaan pada '.$year.' perlu direkodkan.'
                            : 'There is no '.$balanceType->name.' balance for '.$year.', so leave in '.$year
                                .' cannot be applied for here. Ask HR if a '.$year.' absence needs recording.'];
                    }
                }
            }

            $plan = LeaveLedger::plan($leave, lock: true, countPending: true);
            $summary = LeaveLedger::summary($plan['segments']);

            if ($plan['hasQuota'] && ! $type->is_unplanned && $summary['unpaid'] > 0) {
                return ['date_from', app()->isLocale('ms')
                    ? 'Ini melebihi baki '.mb_strtolower(LeaveType::malayName($type->name)).' anda untuk '
                        .collect($this->shortYears($plan['segments']))->map(fn (float $d, int $y) => $y.' (lebih '.$num($d).' hari)')->implode(' dan ')
                        .'. Hari yang menunggu keputusan sudah dikira. Pendekkan tarikh, atau mohon cuti tanpa gaji.'
                    : 'That is more '.$type->name.' leave than you have left for '
                        .collect($this->shortYears($plan['segments']))->map(fn (float $d, int $y) => $y.' ('.$num($d).' day'.($d == 1 ? '' : 's').' over)')->implode(' and ')
                        .'. Days awaiting a decision are counted. Shorten the dates, or apply for Unpaid leave instead.'];
            }

            $leave->save();

            return null;
        }, LeaveLedger::ATTEMPTS);

        if ($refusal !== null) {
            if ($attachmentPath) {
                Storage::disk(self::ATTACHMENT_DISK)->delete($attachmentPath);
            }

            return back()->withInput()->withErrors([$refusal[0] => $refusal[1]]);
        }

        $body = $employee->name.' · '.$days.' day'.($days == 1 ? '' : 's');
        if ($filedById) {
            AuditLog::record('Filed leave on behalf', $body.' · '.$type->name);
        }

        if ($this->skipsVerification($request, $employee)) {
            // Nobody sits above a final-approval-tier requester: no verify step, straight to
            // final approval.
            $this->notifyManagementToApprove(
                $leave->tenant_id,
                'Leave awaiting final approval',
                $body,
                route('app.screen', 'approvals-leave'),
            );
        } else {
            // Step 1 of the gate: the request goes to the immediate superior (org chart) to
            // verify. No superior set → it waits at 'submitted' until one is assigned.
            $this->notifyManagerToVerify(
                $employee,
                'Leave awaiting your verification',
                $body,
                route('app.screen', 'approvals-leave'),
            );
        }

        $unpaid = $summary['unpaid'] ?? 0;
        if ($ms) {
            return back()->with('ok', 'Permohonan cuti dihantar'.($filedById ? ' untuk '.$employee->name : '').' ('.$days.' hari'
                .($unpaid > 0 ? ', '.$unpaid.' daripadanya tanpa gaji melainkan ada baki lagi semasa diluluskan' : '').').');
        }
        $for = $filedById ? ' for '.$employee->name : '';
        $unpaidNote = $unpaid > 0
            ? ', '.$unpaid.' of them unpaid unless more balance is free when it is approved'
            : '';

        return back()->with('ok', "Leave application submitted{$for} ({$days} day".($days == 1 ? '' : 's').$unpaidNote.').');
    }

    /** HR or a manager filed this request for someone else. */
    private function filedOnBehalf(LeaveRequest $leave): bool
    {
        return $leave->filed_by_id !== null;
    }

    /**
     * Unpaid days per year of a plan: what a planned request is short by.
     *
     * @param  list<array{paid: bool, days: float, byYear: array<int, float>}>  $segments
     * @return array<int, float>
     */
    private function shortYears(array $segments): array
    {
        $short = [];
        foreach ($segments as $segment) {
            if (! $segment['paid']) {
                foreach ($segment['byYear'] as $year => $d) {
                    $short[$year] = ($short[$year] ?? 0.0) + $d;
                }
            }
        }

        return $short;
    }

    /**
     * HR grants a quota of an HR-granted type (Replacement) rather than booking the day
     * itself. The days land on the employee's balance and they apply against it like any
     * other leave, through the usual verify-then-approve chain. Each grant keeps its own
     * row so the remark ("worked 31 Aug") stays attached to the days it earned — a single
     * running total could not say where any of it came from.
     *
     * Days are signed: a negative grant is how a mis-typed one is corrected. The balance
     * is floored at zero so a correction can never push it below nothing.
     */
    public function grant(Request $request): RedirectResponse
    {
        $this->authorizeTenantRole($request, ['management', 'hr']);

        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'leave_type_id' => ['required', 'integer'],
            // Half days are real: someone who worked a half rest day earns 0.5.
            'days' => ['required', 'numeric', 'between:-365,365', 'not_in:0', 'multiple_of:0.5'],
            'remark' => ['required', 'string', 'max:255'],
        ]);

        // Both models are tenant-scoped, so an id from another tenant simply finds nothing.
        // whereKey()->first() rather than find(): it resolves to one model, not the
        // model-or-collection union find() carries, so the guards below stay typed.
        $employee = Employee::active()->whereKey($data['employee_id'])->first();
        abort_unless($employee !== null, 422);

        $type = LeaveType::whereKey($data['leave_type_id'])->first();
        abort_unless($type !== null, 422);

        // Only HR-granted types work this way. Granting quota of an ordinary type would
        // hand out entitlement that the Leave Setup grid — the one place a yearly
        // entitlement is meant to be set — knows nothing about.
        abort_unless($type->is_hr_granted_only, 422, 'That leave type is not granted as a quota.');

        $days = (float) $data['days'];
        $actorId = $request->attributes->get('employee')?->id;

        $balanceAfter = DB::transaction(function () use ($employee, $type, $days, $data, $actorId): float {
            LeaveLedger::lockPerson($employee->id);
            // tenant_id is auto-filled by the BelongsToTenant trait.
            $employee->leaveGrants()->create([
                'leave_type_id' => $type->id,
                'days' => $days,
                'remark' => $data['remark'],
                'granted_by_id' => $actorId,
            ]);

            // lockForUpdate so two grants in the same second cannot both read the old
            // balance and have the second overwrite the first.
            $balance = $employee->leaveBalances()
                ->where('leave_type_id', $type->id)
                ->lockForUpdate()
                ->first();

            $after = max(0, ($balance ? (float) $balance->balance : 0.0) + $days);

            if ($balance) {
                $balance->update(['balance' => $after]);
            } else {
                $employee->leaveBalances()->create(['leave_type_id' => $type->id, 'balance' => $after]);
            }

            return $after;
        });

        $num = fn (float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.');

        AuditLog::record('Granted leave quota', $employee->name.' · '.$type->name.' · '.$num($days).'d · '.$data['remark']);

        AppNotification::send(
            $employee->user_id,
            $days > 0 ? $type->name.' quota granted' : $type->name.' quota adjusted',
            $num($days).' day'.(abs($days) == 1 ? '' : 's').' · '.$data['remark']
                .' · '.$num($balanceAfter).' now available',
            route('app.screen', 'leave'),
        );

        return back()->with('ok', app()->isLocale('ms')
            ? $num($days).' hari kuota '.mb_strtolower(LeaveType::malayName($type->name)).' diberi kepada '.$employee->name.' ('.$num($balanceAfter).' tersedia).'
            : $num($days).' day'.(abs($days) == 1 ? '' : 's').' of '.$type->name
                .' quota granted to '.$employee->name.' ('.$num($balanceAfter).' available).');
    }

    /**
     * HR corrects a grant it already made: the days and the remark, nothing else. Changing
     * who it belongs to would be a different grant altogether, so that stays a new row.
     * The balance moves by the difference, and a correction that would take it below zero
     * is refused rather than floored — those days have already been taken.
     */
    public function updateGrant(Request $request, int $grant): RedirectResponse
    {
        $this->authorizeTenantRole($request, ['management', 'hr']);

        $data = $request->validate([
            'days' => ['required', 'numeric', 'between:-365,365', 'not_in:0', 'multiple_of:0.5'],
            'remark' => ['required', 'string', 'max:255'],
        ]);

        // Resolved here rather than by route-model binding: binding runs before the tenant
        // is resolved, so a bound model can come from another tenant.
        $leaveGrant = LeaveGrant::with(['employee', 'leaveType'])->whereKey($grant)->first();
        abort_unless($leaveGrant !== null, 404);

        $employee = $leaveGrant->employee;
        $type = $leaveGrant->leaveType;
        abort_unless($employee !== null && $type !== null, 422);

        $was = (float) $leaveGrant->days;
        $days = (float) $data['days'];
        $delta = $days - $was;

        $num = fn (float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.');

        $balanceAfter = DB::transaction(function () use ($leaveGrant, $employee, $type, $days, $delta, $data): ?float {
            LeaveLedger::lockPerson($employee->id);
            $balance = $employee->leaveBalances()
                ->where('leave_type_id', $type->id)
                ->lockForUpdate()
                ->first();

            $after = ($balance ? (float) $balance->balance : 0.0) + $delta;

            // Below zero means the days are already spent on approved leave.
            if ($after < 0) {
                return null;
            }

            $leaveGrant->update(['days' => $days, 'remark' => $data['remark']]);

            if ($balance) {
                $balance->update(['balance' => $after]);
            } else {
                $employee->leaveBalances()->create(['leave_type_id' => $type->id, 'balance' => $after]);
            }

            return $after;
        });

        if ($balanceAfter === null) {
            return back()->withErrors([
                'days' => app()->isLocale('ms')
                    ? 'Kuota '.mb_strtolower(LeaveType::malayName($type->name)).' '.$employee->name.' akan jadi kurang daripada yang sudah diambil. Ia tidak boleh kurang daripada '
                        .$num($was - (float) ($employee->leaveBalances()
                            ->where('leave_type_id', $type->id)->value('balance') ?? 0)).' hari.'
                    : 'That would leave '.$employee->name.' with less '.$type->name
                        .' quota than has already been taken. It cannot go below '
                        .$num($was - (float) ($employee->leaveBalances()
                            ->where('leave_type_id', $type->id)->value('balance') ?? 0)).' days.',
            ]);
        }

        AuditLog::record('Edited leave quota grant', $employee->name.' · '.$type->name.' · '
            .$num($was).'d → '.$num($days).'d · '.$data['remark']);

        if ($delta != 0.0) {
            AppNotification::send(
                $employee->user_id,
                $type->name.' quota adjusted',
                'Now '.$num($days).' day'.(abs($days) == 1 ? '' : 's').' · '.$data['remark']
                    .' · '.$num($balanceAfter).' now available',
                route('app.screen', 'leave'),
            );
        }

        return back()->with('ok', app()->isLocale('ms')
            ? 'Pemberian dikemas kini: '.$employee->name.' · '.$num($days).' hari '.mb_strtolower(LeaveType::malayName($type->name)).' ('.$num($balanceAfter).' tersedia).'
            : 'Grant updated: '.$employee->name.' · '.$num($days).' day'
                .(abs($days) == 1 ? '' : 's').' of '.$type->name.' ('.$num($balanceAfter).' available).');
    }

    /** Step 1: the immediate superior verifies, moving the request on to management. */
    public function verify(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->assertVerifier($request, $leaveRequest->employee, $leaveRequest->tenant_id);
        abort_unless($leaveRequest->status === 'submitted', 422, 'Only submitted requests can be verified.');

        $note = $request->validate(['verify_note' => ['nullable', 'string', 'max:500']])['verify_note'] ?? null;

        $this->applyVerification($leaveRequest, $request->attributes->get('employee')?->id, $note);

        return back()->with('ok', app()->isLocale('ms')
            ? 'Cuti '.$leaveRequest->employee->name.' disahkan. Dihantar kepada pengurusan untuk kelulusan.'
            : 'Leave verified for '.$leaveRequest->employee->name.'. Sent to management for approval.');
    }

    /** Step 2: management gives final approval and the matching balance is decremented. */
    public function approve(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->assertApprover($request, $leaveRequest->employee, $leaveRequest->tenant_id, $leaveRequest->verified_by_id, $leaveRequest->filed_by_id);
        $this->assertApprovableStage($request, $leaveRequest, 'A request must be verified by the immediate superior before approval.');

        $this->applyApproval($leaveRequest, $request->attributes->get('employee')?->id);

        return back()->with('ok', app()->isLocale('ms') ? 'Cuti '.$leaveRequest->employee->name.' diluluskan.' : 'Leave approved for '.$leaveRequest->employee->name.'.');
    }

    /**
     * Verify one request in bulk from the superior's queue. Only the actor's own
     * still-submitted reports are touched (scopeToVerify already enforces this), so
     * anything outside their queue is silently skipped rather than erroring the batch.
     */
    public function bulkVerify(Request $request): RedirectResponse
    {
        $ids = $this->requestedIds($request);
        abort_if($ids === [], 422, app()->isLocale('ms') ? 'Pilih sekurang-kurangnya satu permohonan.' : 'Select at least one request.');

        $actorId = $request->attributes->get('employee')?->id;
        $eligible = $this->scopeToVerify(LeaveRequest::with('employee', 'leaveType'), $request)->whereKey($ids)->get();

        foreach ($eligible as $leaveRequest) {
            $this->applyVerification($leaveRequest, $actorId);
        }

        return back()->with('ok', app()->isLocale('ms') ? $eligible->count().' permohonan disahkan dan dihantar kepada pengurusan.' : $eligible->count().' request(s) verified and sent to management.');
    }

    /**
     * Approve many verified requests at once. scopeToApprove limits to verified rows for
     * management; the loop additionally enforces segregation of duties (never your own
     * request, never one you verified) so bulk can't bypass the single-action guards.
     */
    public function bulkApprove(Request $request): RedirectResponse
    {
        $ids = $this->requestedIds($request);
        abort_if($ids === [], 422, app()->isLocale('ms') ? 'Pilih sekurang-kurangnya satu permohonan.' : 'Select at least one request.');

        $actorId = $request->attributes->get('employee')?->id;
        $eligible = $this->scopeToApprove(LeaveRequest::with('employee', 'leaveType'), $request)
            ->whereKey($ids)
            ->where(fn ($q) => $q->whereNull('verified_by_id')->orWhere('verified_by_id', '!=', $actorId))
            ->where('employee_id', '!=', $actorId)
            ->where(fn ($q) => $q->whereNull('filed_by_id')->orWhere('filed_by_id', '!=', $actorId))
            ->get();

        $done = 0;
        foreach ($eligible as $leaveRequest) {
            if ($this->applyApproval($leaveRequest, $actorId)) {
                $done++;
            }
        }

        return back()->with('ok', app()->isLocale('ms') ? $done.' permohonan diluluskan.' : $done.' request(s) approved.');
    }

    /** Normalise the posted id list to a clean array of ints. */
    private function requestedIds(Request $request): array
    {
        return collect($request->input('ids', []))
            ->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Flip a submitted request to verified and fan out the notifications. $note is the
     * verifier's comment, typed on the single-request action; bulk verify carries none.
     */
    private function applyVerification(LeaveRequest $leaveRequest, ?int $actorId, ?string $note = null): void
    {
        $leaveRequest->update([
            'status' => 'verified',
            'verified_by_id' => $actorId,
            'verified_at' => now(),
            'verify_note' => $note,
        ]);

        AuditLog::record('Verified leave', $leaveRequest->employee->name.' · '.$leaveRequest->days.'d');
        $this->notifyManagementToApprove(
            $leaveRequest->tenant_id,
            'Leave awaiting approval',
            $leaveRequest->employee->name.' · '.$leaveRequest->days.' day(s) — verified',
            route('app.screen', 'approvals-leave'),
        );
        AppNotification::send(
            $leaveRequest->employee->user_id,
            'Leave verified',
            'Your leave was verified and is awaiting final approval',
            route('app.screen', 'leave'),
        );
    }

    /**
     * Flip a verified (or overdue submitted) request to approved and decrement the matching
     * balance, atomically.
     * Returns false if another approve won the race (so the caller doesn't double-count).
     */
    private function applyApproval(LeaveRequest $leaveRequest, ?int $actorId): bool
    {
        $reconciled = 0;
        $originalDays = (float) $leaveRequest->days;
        $unpaidDays = 0.0;

        $flipped = DB::transaction(function () use ($leaveRequest, $actorId, &$reconciled, &$unpaidDays) {
            // The person first: see LeaveLedger::lockPerson.
            LeaveLedger::lockPerson($leaveRequest->employee_id);
            // Atomic compare-and-set: two concurrent approves can both pass the status
            // check, but only one flips verified→approved here. The loser matches zero
            // rows and must NOT decrement the balance again.
            // Matches the stage the caller checked: verified, or submitted when the manager
            // ran out of time to verify (see isOverdueForApproval).
            $ok = LeaveRequest::whereKey($leaveRequest->id)
                ->where('status', $leaveRequest->status)
                ->update(['status' => 'approved', 'approved_by_id' => $actorId, 'approved_at' => now()]);

            if ($ok === 0) {
                return false;
            }

            // Each day comes off its own year's balance of the type it spends (Emergency
            // spends Annual). Days that balance cannot pay for do not block the absence:
            // they become Unpaid leave, split off as their own approved rows.
            $type = $leaveRequest->leaveType;
            $overflow = [];

            if ($type?->is_hr_granted_only) {
                // A granted quota (Replacement) never spills onto Unpaid: store() caps the
                // application at the days HR granted, so an overrun here would mean the
                // quota shrank after the application went in — and turning days someone
                // already worked into unpaid leave is the wrong way to settle that. The
                // balance simply floors at zero.
                $balance = LeaveLedger::rowFor($leaveRequest->employee, $type, $leaveRequest->date_from->year, lock: true);
                $taken = $balance ? min((float) $leaveRequest->days, max(0.0, (float) $balance->balance)) : 0.0;
                $balance?->update(['balance' => max(0, $balance->balance - (float) $leaveRequest->days)]);
                $leaveRequest->update(['charged' => $balance ? [[$type->id, null, $taken]] : []]);
            } elseif ($type) {
                $plan = LeaveLedger::plan($leaveRequest, lock: true);
                if ($plan['hasQuota']) {
                    ['unpaid' => $unpaidDays, 'overflow' => $overflow] = $this->settle($leaveRequest, $plan, $actorId);
                } else {
                    $leaveRequest->update(['charged' => []]);
                }
            }

            // Leave→timesheet is otherwise pull-based: LockedDays only materialises the
            // "On Leave" rows when a week is displayed or saved. A week saved BEFORE this
            // approval would silently disagree with the approved leave until re-saved, so
            // push the leave into any already-stored week here. Same transaction as the
            // flip + balance so the approval never half-succeeds. The row is 'approved' on
            // this connection now, so LockedDays sees it.
            $reconciled = app(WeekReconciler::class)->reconcileForLeave($leaveRequest);
            foreach ($overflow as $part) {
                $reconciled += app(WeekReconciler::class)->reconcileForLeave($part);
            }

            return true;
        });

        if (! $flipped) {
            return false;
        }

        $action = $leaveRequest->status === 'submitted' ? 'Approved leave without verification (manager did not verify in time)' : 'Approved leave';
        AuditLog::record($action, $leaveRequest->employee->name.' · '.$originalDays.'d'
            .($unpaidDays > 0 ? ' ('.$unpaidDays.'d unpaid)' : ''));
        if ($reconciled > 0) {
            AuditLog::record('Reconciled timesheet', $leaveRequest->employee->name.' · '.$reconciled.' week(s) updated for approved leave');
        }
        AppNotification::send(
            $leaveRequest->employee->user_id,
            'Leave approved',
            ($leaveRequest->leaveType?->name ?? 'Leave').' · '.$leaveRequest->days.' day(s)'
                .($unpaidDays > 0 ? ' — '.$unpaidDays.' day(s) beyond your balance approved as unpaid leave' : ''),
            route('app.screen', 'leave'),
        );

        return true;
    }

    /**
     * Charge an approved request day by day to its own year's balance, and split the days
     * that balance cannot pay for onto Unpaid leave. The request keeps its first stretch of
     * dates; every later stretch (paid or unpaid) becomes its own approved row, so each row
     * is either wholly paid or wholly unpaid and payroll pulls the unpaid ones as before.
     * Emergency leave shares the Annual quota, so once that quota is spent the absence still
     * stands — it just stops being paid.
     *
     * @param  array{rows: array<int, ?LeaveBalance>, segments: list<array{from: string, to: string, paid: bool, days: float, byYear: array<int, float>}>}  $plan
     * @return array{unpaid: float, overflow: list<LeaveRequest>}
     */
    private function settle(LeaveRequest $leaveRequest, array $plan, ?int $actorId): array
    {
        $segments = $plan['segments'];
        // Takes the days off each year's row and returns what was taken, entry by entry, so
        // a cancel can hand back exactly that.
        $charge = function (array $byYear) use ($plan): array {
            $taken = [];
            foreach ($byYear as $year => $days) {
                $row = $plan['rows'][$year] ?? null;
                if ($row === null) {
                    continue;
                }
                $taken[] = [$row->leave_type_id, $year, min((float) $days, max(0.0, (float) $row->balance))];
                $row->update(['balance' => max(0, (float) $row->balance - $days)]);
            }

            return $taken;
        };

        $unpaidDays = (float) collect($segments)->where('paid', false)->sum('days');
        if ($unpaidDays <= 0) {
            $leaveRequest->update(['charged' => $charge(LeaveLedger::daysByYear($leaveRequest))]);

            return ['unpaid' => 0.0, 'overflow' => []];
        }

        // is_unpaid, not a name match — a company renaming this type (or seeding it in
        // Malay) must not silently stop overflow from converting to unpaid leave. See the
        // 2026_08_25_210000 migration.
        $unpaid = LeaveType::where('is_unpaid', true)->first();

        if (! $unpaid) {
            AuditLog::record('Leave over balance', $leaveRequest->employee->name.' · '
                .$unpaidDays.'d unconverted — no Unpaid leave type configured');
            $taken = [];
            foreach ($segments as $segment) {
                if ($segment['paid']) {
                    $taken = [...$taken, ...$charge($segment['byYear'])];
                }
            }
            $leaveRequest->update(['charged' => $taken]);

            return ['unpaid' => 0.0, 'overflow' => []];
        }

        $last = array_key_last($segments);
        $overflow = [];
        $originalType = $leaveRequest->leaveType;
        $requestFrom = $leaveRequest->date_from->copy();
        $requestTo = $leaveRequest->date_to->copy();
        foreach ($segments as $i => $segment) {
            // Days off between two stretches belong to the earlier one, so the rows tile the
            // original dates with no gap and no overlap.
            $from = $i === 0 ? $requestFrom->copy() : Carbon::parse($segments[$i - 1]['to'])->addDay();
            $to = $i === $last ? $requestTo->copy() : Carbon::parse($segment['to']);
            $segmentType = $segment['paid'] ? $originalType : $unpaid;
            $taken = $segment['paid'] ? $charge($segment['byYear']) : [];

            if ($i === 0) {
                $leaveRequest->update(['leave_type_id' => $segmentType->id, 'date_from' => $from, 'date_to' => $to, 'days' => $segment['days'], 'charged' => $taken]);
                $leaveRequest->setRelation('leaveType', $segmentType);

                continue;
            }

            $overflow[] = LeaveRequest::create([
                'tenant_id' => $leaveRequest->tenant_id,
                'employee_id' => $leaveRequest->employee_id,
                'part_of_id' => $leaveRequest->id,
                'leave_type_id' => $segmentType->id,
                'date_from' => $from,
                'date_to' => $to,
                'days' => $segment['days'],
                'charged' => $taken,
                'reason' => $leaveRequest->reason,
                'status' => 'approved',
                'verified_by_id' => $leaveRequest->verified_by_id,
                'verified_at' => $leaveRequest->verified_at,
                'approved_by_id' => $actorId,
                'approved_at' => now(),
            ]);
        }

        return ['unpaid' => $unpaidDays, 'overflow' => $overflow];
    }

    /**
     * The requester withdraws their own application. Before approval this is a plain
     * withdrawal. An already-approved request can still be withdrawn as long as it hasn't
     * started yet and hasn't been pulled into a finalised payslip — cancelling restores the
     * balance it decremented and strips the "On Leave" rows it pushed into any stored
     * (not-yet-approved) timesheet week.
     */
    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->assertSameTenant($leaveRequest->tenant_id);
        $actor = $request->attributes->get('employee');
        abort_unless($actor && $actor->id === $leaveRequest->employee_id, 403);

        $cancelled = DB::transaction(function () use ($leaveRequest) {
            LeaveLedger::lockPerson($leaveRequest->employee_id);
            // Row lock so a cancel can never race past an approval that already decremented
            // the balance — the eligibility check and the flip happen against the same row.
            // A stretch split off at approval is cancelled with the request it belongs to.
            $fresh = LeaveRequest::whereKey($leaveRequest->part_of_id ?? $leaveRequest->id)->lockForUpdate()->first();

            $wasApproved = $fresh->status === 'approved';
            // The parts go with the request, so none of them may be in a payslip either.
            $parts = $wasApproved ? $fresh->parts()->where('status', 'approved')->lockForUpdate()->get() : collect();
            $eligible = in_array($fresh->status, ['submitted', 'verified'], true)
                || ($wasApproved && $fresh->paid_at === null && $fresh->date_from->isFuture()
                    && $parts->every(fn (LeaveRequest $part) => $part->paid_at === null));

            if (! $eligible) {
                // A part payroll already deducted: say which payslip, on the Leave screen.
                $paid = collect([$fresh, ...$parts])->first(fn (LeaveRequest $r) => $r->paid_at !== null);

                return $paid ?? false;
            }

            $fresh->update(['status' => 'cancelled']);

            if ($wasApproved) {
                // The approval spent the balance, so calling the leave off hands the days
                // back — granted replacement quota included: those days were earned by
                // working a rest day and are not forfeited by changing plans. Each day goes
                // back to the balance it was really taken from (see LeaveLedger::refund).
                LeaveLedger::refund($fresh);
                app(WeekReconciler::class)->reconcileForLeave($fresh);

                foreach ($parts as $part) {
                    $part->update(['status' => 'cancelled']);
                    LeaveLedger::refund($part);
                    app(WeekReconciler::class)->reconcileForLeave($part);
                }
            }

            return true;
        });

        if ($cancelled instanceof LeaveRequest) {
            return redirect()->route('app.screen', ['screen' => 'leave', 'tab' => 'mine'])->with('leaveCancelRefused', $cancelled->paidPayslipMessage());
        }

        abort_unless($cancelled, 422, app()->isLocale('ms')
            ? 'Hanya permohonan yang masih menunggu kelulusan, atau cuti diluluskan yang belum bermula, boleh dibatalkan.'
            : 'Only an application still awaiting approval, or an approved leave that hasn\'t started yet, can be cancelled.');

        AuditLog::record('Cancelled leave', $actor->name.' · '.$leaveRequest->days.'d');

        return back()->with('ok', app()->isLocale('ms') ? 'Permohonan cuti dibatalkan.' : 'Leave application cancelled.');
    }

    public function reject(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->assertCanReject($request, $leaveRequest);

        $leaveRequest->update([
            'status' => 'rejected',
            'rejected_by_id' => $request->attributes->get('employee')?->id,
            'rejected_at' => now(),
        ]);
        AuditLog::record('Rejected leave', $leaveRequest->employee->name);
        AppNotification::send(
            $leaveRequest->employee->user_id,
            'Leave declined',
            ($leaveRequest->leaveType?->name ?? 'Leave').' request was declined',
            route('app.screen', 'leave'),
        );

        return back()->with('ok', app()->isLocale('ms') ? 'Cuti '.$leaveRequest->employee->name.' ditolak.' : 'Leave rejected for '.$leaveRequest->employee->name.'.');
    }

    /**
     * Stream a leave supporting document through an auth-gated action (never a public
     * URL). Medical certificates and maternity letters are sensitive: only the
     * requester, their immediate superior (the verifier) and management/HR may view.
     */
    public function attachment(Request $request, LeaveRequest $leaveRequest): StreamedResponse
    {
        $this->assertSameTenant($leaveRequest->tenant_id);
        abort_unless($leaveRequest->attachment_path, 404);

        /** @var Employee|null $actor */
        $actor = $request->attributes->get('employee');
        $role = $request->attributes->get('tenantRole');

        $isOwner = $actor && $actor->id === $leaveRequest->employee_id;
        $isSuperior = $actor && $leaveRequest->employee?->reports_to_id === $actor->id;
        $isPrivileged = in_array($role, ['management', 'hr'], true);

        abort_unless($isOwner || $isSuperior || $isPrivileged, 403);
        abort_unless(Storage::disk(self::ATTACHMENT_DISK)->exists($leaveRequest->attachment_path), 404);

        // Inline, not an attachment: an MC is looked at before a decision, so the browser
        // should render it in a tab rather than drop a file in Downloads. Every allowed
        // mime (pdf/jpg/png) previews natively.
        return Storage::disk(self::ATTACHMENT_DISK)->response(
            $leaveRequest->attachment_path,
            AttachmentName::build(
                $leaveRequest->employee?->name,
                'leave',
                $leaveRequest->id,
                $leaveRequest->attachment_path,
                $leaveRequest->date_from,
            ),
        );
    }
}
