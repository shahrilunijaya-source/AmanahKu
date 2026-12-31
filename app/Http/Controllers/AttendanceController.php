<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Attendance\ClockService;
use App\Attendance\HolidayEve;
use App\Models\AppNotification;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Tenancy\CurrentTenant;
use App\Timesheet\DayReminder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceController extends Controller
{
    /** Managers/HR may view a team member's clock selfie; anyone else only their own. */
    private const PRIVILEGED_ROLES = ['manager', 'management', 'hr'];

    /** Clock-in/out selfies live on the private disk — never a public URL (AK-SEC-05). */
    private const PHOTO_DISK = 'local';

    public function __construct(private ClockService $clock) {}

    /** Clock in or out for today. Geofence + punctuality rules live in ClockService. */
    public function clock(Request $request): RedirectResponse
    {
        $employee = $request->attributes->get('employee');
        abort_unless($employee, 403, 'No employee profile in this workspace.');

        // Caught only to leave a trace, then rethrown untouched so the normal redirect and
        // error bag still reach the screen. Without this, the single most likely cause of
        // "I cannot clock in on my phone" — a camera selfie larger than the 4MB rule, or
        // larger than whatever PHP's own upload limit is on the host — produced no record
        // anywhere: a validation failure is an ordinary 302, so it reaches neither the
        // fault table nor any log line.
        try {
            $validated = $this->validateClock($request);
        } catch (ValidationException $e) {
            AttendanceAttempt::record(
                $employee,
                is_string($action = $request->input('action')) ? $action : null,
                'invalid',
                collect($e->errors())->flatten()->first(),
                $request->filled('latitude') && $request->filled('longitude'),
                $request->file('photo'),
            );

            throw $e;
        }

        $lat = isset($validated['latitude']) ? (float) $validated['latitude'] : null;
        $lng = isset($validated['longitude']) ? (float) $validated['longitude'] : null;
        $justification = $validated['justification'] ?? null;
        $workMode = $validated['work_mode'] ?? 'office_home';
        $now = Carbon::now();

        // Selfie — captured on either clock-in (arrival proof) or clock-out
        // (departure proof). Stored on the PRIVATE disk (with GPS + timestamp, this is
        // sensitive biometric/location data) and served only through the auth-gated
        // photo() action below — never a public, permanent URL.
        $photoPath = $request->hasFile('photo')
            ? $request->file('photo')->store('attendance-photos', self::PHOTO_DISK)
            : null;

        if ($validated['action'] === 'in') {
            $result = $this->clock->clockIn($employee, $lat, $lng, $justification, $photoPath, $now, $workMode);
        } else {
            $result = $this->clock->clockOut($employee, $lat, $lng, $justification, $photoPath, $now, $workMode);
        }

        // A refused punch never reaches a record, so the selfie it carried would sit on the
        // private disk with nothing pointing at it — forever, and at up to 4MB a go. Drop
        // the file with the punch that was rejected.
        if ($result['status'] !== 'ok' && $photoPath !== null) {
            Storage::disk(self::PHOTO_DISK)->delete($photoPath);
        }

        // Every outcome, not only the refusals: a run of successful desktop punches next to
        // a run of refused phone punches is the comparison that names the cause, and it only
        // exists if the successes are recorded too. Two rows per employee per day.
        AttendanceAttempt::record(
            $employee,
            $validated['action'],
            $result['status'],
            $result['message'],
            $lat !== null && $lng !== null,
            $request->file('photo'),
        );

        // One audit line per successful punch (contract: audit-log.md). The service
        // writes/updates the record but returns only a status/message pair, so the row
        // is re-read here rather than threaded back through ClockService's return shape.
        if ($result['status'] === 'ok') {
            $record = $employee->attendanceRecords()->onDate($now)->first();
            if ($record) {
                AuditLog::change(
                    $record,
                    $validated['action'] === 'in' ? 'clock_in' : 'clock_out',
                    null,
                    $now->format('H:i:s'),
                );
            }
        }

        // Understood and declined — a second clock-in on a day already punched. Not a
        // success: a green tick here reads as "punched again", which is the one thing it
        // did not do, and staff then believe they clocked twice.
        if ($result['status'] === 'noop') {
            return back()->with('info', $result['message']);
        }

        // Backstop: server insists on a reason for an out-of-radius / early clock event.
        // The screen re-opens the justification field from this flash + error bag.
        if ($result['status'] === 'needs_justification') {
            return back()
                ->withInput()
                ->with('attendance_justify', $validated['action'])
                ->withErrors(['justification' => $result['message']]);
        }

        // Same backstop for the mandatory off-site selfie. A file input cannot be refilled
        // from old input, so the screen asks for a fresh capture.
        //
        // The flash, not the error bag, is what tells the screen this is a demand for a
        // selfie rather than a complaint about the one that was sent. A file too large or
        // in a format the server will not take lands in the same `photo` error key, and the
        // screen used to read any entry there as "no selfie attached" — so a staff member
        // who did attach one was told to attach one, took the same oversized photo again,
        // and never saw the size message sitting underneath.
        if ($result['status'] === 'needs_photo') {
            return back()
                ->withInput()
                ->with('attendance_photo', $validated['action'])
                ->withErrors(['photo' => $result['message']]);
        }

        // CR-20: a successful clock-out on the eve of a public holiday earns the greeting.
        // The notification row doubles as the once-per-holiday latch (dedupe key), and it
        // is the same bell the 5:30 PM sweep sends to anyone who never clocked out.
        if ($validated['action'] === 'out') {
            $this->greetHolidayEve($request, $employee, $now);
        }

        return back()
            ->with('clock_ok', $result['message'])
            ->with('clock_reminder', $this->timesheetLine($employee, $validated['action'], $now));
    }

    /**
     * The quiet timesheet line for the clock card: today's day after a clock-out, the
     * previous working day after a clock-in, only when that day is not submitted. The punch
     * is already saved, so any failure here means no line, never a failed clock.
     *
     * @return array<string, string>|null
     */
    private function timesheetLine(Employee $employee, string $action, Carbon $now): ?array
    {
        try {
            $reminder = app(DayReminder::class);

            if ($action === 'out') {
                return $reminder->owes($employee, $now) ? $reminder->cardLine($now, true) : null;
            }

            $day = $reminder->previousOwedDay($employee, $now);

            return $day === null ? null : $reminder->cardLine($day, false);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The session's current CSRF token, for a clock page that has sat open long enough for
     * its own token to go stale. The page asks for this right before it sends a punch, so a
     * remembered sign-in that quietly started a new session still posts a token that matches.
     * Doubles as the connectivity check: a failed fetch tells the page nothing was sent.
     */
    public function token(Request $request): JsonResponse
    {
        return response()->json(['token' => $request->session()->token()]);
    }

    private function greetHolidayEve(Request $request, Employee $employee, Carbon $now): void
    {
        $eve = app(HolidayEve::class)->forDay($now);
        if ($eve === null) {
            return;
        }

        $payload = app(HolidayEve::class)->payload($eve['holiday'], $eve['next_working_day']);
        $fresh = AppNotification::send(
            $employee->user_id,
            $payload['name'].' · '.$payload['greeting_en'],
            'See you on '.$eve['next_working_day']->format('l j M').'.',
            route('app.screen', 'attendance'),
            HolidayEve::dedupeKey($payload['holiday_id']),
        );

        if ($fresh) {
            $request->session()->flash('holiday_eve', $payload);
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validateClock(Request $request): array
    {
        return $request->validate([
            'action' => ['required', 'in:in,out'],
            // The mode the employee declared before punching. Nullable so an older cached
            // page, or any client that omits the field, still punches — read as office_home,
            // which is exactly the behaviour that existed before the pill.
            'work_mode' => ['nullable', 'in:office_home,site_visit'],
            // GPS is expected but not mandatory. Devices that cannot produce a fix at all
            // (a desk machine with no GPS chip and no usable network lookup) would otherwise
            // be locked out of clocking for good. ClockService charges a coordinate-less
            // punch a reason, a selfie and a permanent no_location flag instead, which keeps
            // the day on the record rather than pushing it into a hand-keyed entry that
            // carries no evidence at all.
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            // 4MB is the app's own ceiling. It is NOT the one that usually bites: PHP
            // refuses an upload over the host's upload_max_filesize before any rule here
            // runs (production is set to 2M), and a file it refused arrives as an invalid
            // upload with its size thrown away. Lowering this number would not catch that
            // — the `uploaded` message below is what speaks to it.
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:4096'],
            'justification' => ['nullable', 'string', 'max:500'],
        ], [
            // Laravel says "The photo failed to upload." for every upload PHP refused,
            // which is true and useless: it names no size, no limit and no next step, and
            // it reads like a network blip rather than a photo that was too big. Size is
            // much the most likely cause on a phone, so lead with it — but hedged, because
            // this key also fires for an upload cut off mid-send, and stating the wrong
            // cause with confidence is worse than the vague message it replaces. Retaking
            // through the in-app camera is the right move either way.
            'photo.uploaded' => 'That selfie did not make it to the server, usually because '
                .'it was too large ('.self::uploadCeilingMb().'MB is the limit). Take it again '
                .'with the in-app camera, which shrinks the picture, rather than attaching one '
                .'from your gallery.',
        ]);
    }

    /**
     * The largest upload this host will physically accept, in whole megabytes.
     *
     * Symfony reads BOTH ini limits (upload_max_filesize and post_max_size, either of
     * which can be the smaller) and parses their shorthand — "2M" is not 2 to an (int)
     * cast. Read at call time, never cached: this is a host setting, and on production it
     * belongs to whoever owns the server rather than to this repo.
     */
    private static function uploadCeilingMb(): string
    {
        $bytes = UploadedFile::getMaxFilesize();

        return (string) round($bytes / 1048576, $bytes < 1048576 ? 1 : 0);
    }

    /**
     * Stream a stored clock selfie through an auth-gated action (never a public URL).
     * `$slot` selects the clock-in ('in') or clock-out ('out') photo. Access: the record
     * owner, or a manager/HR in the same workspace. Tenant is asserted explicitly because
     * route-model binding runs before the tenant scope is active (see AK-SEC-04).
     */
    public function photo(Request $request, AttendanceRecord $record, string $slot): StreamedResponse
    {
        abort_unless(in_array($slot, ['in', 'out'], true), 404);
        abort_unless($record->tenant_id === app(CurrentTenant::class)->id(), 403);

        $employee = $request->attributes->get('employee');
        $isOwner = $employee && $record->employee_id === $employee->id;
        if (! $isOwner) {
            $this->authorizeTenantRole($request, self::PRIVILEGED_ROLES);
        }

        $path = $slot === 'in' ? $record->photo_path : $record->clock_out_photo_path;
        abort_unless($path && Storage::disk(self::PHOTO_DISK)->exists($path), 404);

        return Storage::disk(self::PHOTO_DISK)->download($path);
    }
}
