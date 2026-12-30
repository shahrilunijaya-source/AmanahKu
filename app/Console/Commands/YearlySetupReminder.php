<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\Claim;
use App\Models\PublicHoliday;
use App\Models\Tenant;
use App\Models\WorkDayRule;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * From 1 November, tells HR what next year still needs before it starts: public
 * holidays, special work days (working Saturdays) and the medical claim last date.
 * Holidays and one-month special days are entered per year, so they are easy to forget.
 *
 * One bell per gap per year (dedupe key), so HR is told once, not every morning.
 * Read-only: it never changes a holiday, a rule or a setting.
 */
class YearlySetupReminder extends Command
{
    protected $signature = 'hr:yearly-setup-reminder';

    protected $description = 'From 1 November, bell HR once about next year\'s missing holidays, special work days or a medical claim last date that ends before next year is out.';

    public function handle(CurrentTenant $context): int
    {
        $today = Carbon::now();
        if ($today->month < 11) {
            $this->info('Before November; nothing to check.');

            return self::SUCCESS;
        }

        $next = $today->year + 1;
        $sent = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $context->set($tenant);

            try {
                $hr = $tenant->users()->wherePivot('role', 'hr')->pluck('users.id');
                foreach ($this->gaps($tenant, $today, $next) as $key => [$title, $body, $url]) {
                    foreach ($hr as $userId) {
                        $sent += (int) AppNotification::send($userId, $title, $body, $url, "yearly-setup-{$key}-{$tenant->id}-{$next}");
                    }
                }
            } catch (\Throwable $e) {
                report($e);
                $this->error("Yearly setup reminder failed for tenant {$tenant->id}: {$e->getMessage()}");
            }
        }

        $context->set(null);
        $this->info("Yearly setup reminders sent: {$sent}.");

        return self::SUCCESS;
    }

    /**
     * What next year is still missing, keyed for the dedupe key.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private function gaps(Tenant $tenant, Carbon $today, int $next): array
    {
        $gaps = [];

        if (! PublicHoliday::query()->whereYear('date', $next)->exists()) {
            $gaps['holidays'] = [
                "No {$next} public holidays yet · Cuti umum {$next} belum ada",
                "Add next year's holidays so leave and attendance count them. · Masukkan cuti umum tahun depan supaya cuti dan kehadiran mengiranya.",
                route('app.screen', ['screen' => 'leave-setup', 'tab' => 'holidays']),
            ];
        }

        // Only a weekday set month by month this year needs next year's months: an every-month
        // rule on that same weekday already covers it, one on another weekday does not.
        $rules = WorkDayRule::query()->get();
        $missing = $rules->whereNotNull('month')
            ->filter(fn (WorkDayRule $r) => str_starts_with((string) $r->month, $today->year.'-'))
            ->pluck('weekday')->unique()
            ->reject(fn ($weekday) => $rules->contains(fn (WorkDayRule $r) => (int) $r->weekday === (int) $weekday
                && ($r->month === null || str_starts_with((string) $r->month, $next.'-'))));
        if ($missing->isNotEmpty()) {
            $gaps['special-days'] = [
                "No {$next} special work days yet · Hari bekerja khas {$next} belum ada",
                'This year has working Saturdays (special days) but next year has none. · Tahun ini ada Sabtu bekerja (hari khas) tetapi tahun depan belum ada.',
                route('app.screen', 'settings').'#work-week',
            ];
        }

        $medical = Claim::medicalLastDate($tenant);
        // Told once a year (dedupe key) whenever the last date stops before the end of next
        // year, including 31 Dec this year. A company on a medical panel just ignores it.
        if ($medical !== null && $medical < $next.'-12-31') {
            $shown = Carbon::parse($medical)->format('d/m/Y');
            $gaps['medical-date'] = [
                "Medical claims do not cover {$next} · Tuntutan perubatan tidak meliputi {$next}",
                "The last date is {$shown}. Change it if staff should claim medical in {$next}. · Tarikh akhir ialah {$shown}. Tukar jika staf patut boleh menuntut perubatan pada {$next}.",
                route('app.screen', 'claims-settings').'#ucs-medical-last',
            ];
        }

        return $gaps;
    }
}
