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

    protected $description = 'From 1 November, bell HR once about next year\'s missing holidays, special work days or a passed medical claim last date.';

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

        // Only a company that sets special days month by month needs them again: an
        // every-month rule already covers next year, and a company with none needs none.
        $rules = WorkDayRule::query()->get();
        $monthly = $rules->whereNotNull('month');
        if ($rules->whereNull('month')->isEmpty()
            && $monthly->contains(fn (WorkDayRule $r) => str_starts_with((string) $r->month, (string) $today->year))
            && ! $monthly->contains(fn (WorkDayRule $r) => str_starts_with((string) $r->month, (string) $next))) {
            $gaps['special-days'] = [
                "No {$next} special work days yet · Hari bekerja khas {$next} belum ada",
                'This year has working Saturdays (special days) but next year has none. · Tahun ini ada Sabtu bekerja (hari khas) tetapi tahun depan belum ada.',
                route('app.screen', 'settings').'#work-week',
            ];
        }

        $medical = Claim::medicalLastDate($tenant);
        if ($medical !== null && $medical < $today->toDateString()) {
            $shown = Carbon::parse($medical)->format('d/m/Y');
            $gaps['medical-date'] = [
                'Medical claim last date has passed · Tarikh akhir tuntutan perubatan sudah lepas',
                "Set to {$shown}, so staff cannot claim medical. Change it if they should. · Ditetapkan {$shown}, jadi staf tidak boleh menuntut perubatan. Tukar jika perlu.",
                route('app.screen', 'claims-settings').'#ucs-medical-last',
            ];
        }

        return $gaps;
    }
}
