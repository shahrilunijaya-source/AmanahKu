<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CompanySetupProgress;
use App\Models\PublicHoliday;
use App\Services\FeatureManager;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * The Settings home that /app/setup becomes once setup is finished: every company setting
 * as one row, grouped the way HR thinks, each row a link to the screen that already holds
 * the setting (no setting lives here, none is added or moved). Approved design:
 * amanahku-notes/company-settings/DESIGN.md (Adri, 30 Dec 2026).
 *
 * A row link carries ?from_settings=<row id>, which the opened screen reads to show the
 * "‹ Settings · group" way back, and which brings HR back here after a setting save
 * (App\Http\Middleware\ReturnToSettings).
 */
final class SettingsHome
{
    /** Query key a Settings row adds to the screen it opens. */
    public const FROM = 'from_settings';

    /**
     * Groups in reading order, [key => [en, ms]].
     *
     * @var array<string, array{0:string,1:string}>
     */
    public const GROUPS = [
        'company' => ['Company', 'Syarikat'],
        'time' => ['Working time and public holidays', 'Waktu kerja & cuti umum'],
        'leave' => ['Leave', 'Cuti'],
        'att' => ['Attendance and timesheet', 'Kehadiran & timesheet'],
        'pay' => ['Claims and payroll', 'Tuntutan & gaji'],
        'org' => ['Organisation', 'Organisasi'],
        'people' => ['People and access', 'Orang & akses'],
        'dash' => ['Dashboard and routines', 'Papan pemuka & rutin'],
    ];

    /**
     * Two fixed layouts of rows of two, so both cards of a pair end together at 1440
     * (DESIGN.md rule 7). The reduced one is used when the payroll rows are not listed.
     *
     * @var list<array{0:string,1:string}>
     */
    public const PAIRS_FULL = [['company', 'org'], ['time', 'att'], ['leave', 'people'], ['pay', 'dash']];

    /** @var list<array{0:string,1:string}> */
    public const PAIRS_REDUCED = [['company', 'pay'], ['time', 'org'], ['leave', 'people'], ['att', 'dash']];

    /**
     * Every row. `screen` + `query` (+ `hash`) is the place the setting lives today; `pay`
     * rows are listed for the pay roles only and only while payroll is on; `yearly` rows
     * carry the Yearly tag; `kw` adds search words beyond the two names and sub-lines.
     *
     * @var array<string, array{group:string,en:string,ms:string,den:string,dms:string,screen:string,query?:array<string,string>,hash?:string,kw:string,pay?:bool,yearly?:bool}>
     */
    public const ROWS = [
        // Company
        'profile' => ['group' => 'company', 'en' => 'Company profile', 'ms' => 'Profil syarikat', 'den' => 'Name, address, contact number, logo and colours', 'dms' => 'Nama, alamat, nombor hubungan, logo dan warna', 'screen' => 'settings', 'query' => ['section' => 'profile'], 'kw' => 'workspace brand contact'],
        'statutory' => ['group' => 'company', 'en' => 'Statutory and tax', 'ms' => 'Berkanun & cukai', 'den' => 'LHDN E number, EPF, SOCSO and HRD Corp numbers', 'dms' => 'No. E LHDN, KWSP, PERKESO dan HRD Corp', 'screen' => 'settings', 'query' => ['section' => 'statutory'], 'kw' => 'eis sip tax zakat bank payroll gaji', 'pay' => true],
        'features' => ['group' => 'company', 'en' => 'Modules', 'ms' => 'Modul', 'den' => 'Turn modules such as Leave, Payroll and Claims on or off', 'dms' => 'Aktifkan atau nyahaktifkan modul seperti Cuti, Gaji dan Tuntutan', 'screen' => 'settings', 'query' => ['section' => 'features'], 'kw' => 'feature ciri'],
        'security' => ['group' => 'company', 'en' => 'Sign-in security', 'ms' => 'Keselamatan log masuk', 'den' => 'Two-factor sign-in and passkeys', 'dms' => 'Log masuk dua faktor dan passkey', 'screen' => 'settings', 'query' => ['section' => 'features'], 'hash' => 'sign-in-security', 'kw' => '2fa password kata laluan'],
        // Working time and public holidays
        'workweek' => ['group' => 'time', 'en' => 'Work week', 'ms' => 'Minggu bekerja', 'den' => 'Which days people work each week', 'dms' => 'Hari staf bekerja setiap minggu', 'screen' => 'settings', 'query' => ['section' => 'work_week'], 'kw' => 'weekend hari bekerja'],
        'special' => ['group' => 'time', 'en' => 'Working Saturdays and special days', 'ms' => 'Sabtu bekerja & hari khas', 'den' => 'Rules for Saturdays that count as work, half days or one chosen month', 'dms' => 'Peraturan Sabtu bekerja, separuh hari atau satu bulan tertentu', 'screen' => 'settings', 'query' => ['section' => 'work_week'], 'hash' => 'special-days', 'kw' => 'saturday sabtu special days half day tot', 'yearly' => true],
        'holidays' => ['group' => 'time', 'en' => 'Public holidays', 'ms' => 'Cuti umum', 'den' => 'The list of public holidays for each year', 'dms' => 'Senarai cuti umum bagi setiap tahun', 'screen' => 'leave-setup', 'query' => ['tab' => 'holidays'], 'kw' => 'raya deepavali christmas krismas merdeka hari kebangsaan', 'yearly' => true],
        'approval' => ['group' => 'time', 'en' => 'Approval shortcut', 'ms' => 'Lulus tanpa pengurus', 'den' => 'Days after which HR may approve without the manager', 'dms' => 'Hari sebelum HR boleh meluluskan tanpa pengurus', 'screen' => 'settings', 'query' => ['section' => 'approvals'], 'kw' => 'escalation kelulusan pintasan'],
        'manday' => ['group' => 'time', 'en' => 'Manday rates', 'ms' => 'Kadar manday', 'den' => 'Loading factor, days a month and hours a day', 'dms' => 'Faktor, hari sebulan dan jam sehari', 'screen' => 'position', 'query' => ['tab' => 'rates'], 'kw' => 'manhour loading'],
        // Leave
        'ltypes' => ['group' => 'leave', 'en' => 'Leave types and policy', 'ms' => 'Jenis cuti & dasar', 'den' => 'Entitlement, notice, carry forward and rules for each type', 'dms' => 'Hak, notis, bawa ke hadapan dan syarat bagi setiap jenis', 'screen' => 'leave-setup', 'kw' => 'annual sick tahunan sakit entitlement', 'yearly' => true],
        'lbal' => ['group' => 'leave', 'en' => 'Opening balances', 'ms' => 'Baki awal', 'den' => 'Starting leave balance for each person', 'dms' => 'Baki cuti permulaan bagi setiap staf', 'screen' => 'leave-setup', 'query' => ['tab' => 'balances'], 'kw' => 'balance'],
        'lrep' => ['group' => 'leave', 'en' => 'Replacement leave', 'ms' => 'Cuti ganti', 'den' => 'Give leave for working on a rest day', 'dms' => 'Beri cuti ganti kerana bekerja pada hari rehat', 'screen' => 'leave-setup', 'query' => ['tab' => 'replacement'], 'kw' => 'grant'],
        // Attendance and timesheet
        'late' => ['group' => 'att', 'en' => 'Late grace', 'ms' => 'Tempoh lewat', 'den' => 'Minutes allowed before a clock-in counts as late', 'dms' => 'Minit dibenarkan sebelum daftar masuk dikira lewat', 'screen' => 'attendance-admin', 'kw' => 'lateness kelewatan clock in'],
        'wfh' => ['group' => 'att', 'en' => 'Work from home policy', 'ms' => 'Dasar kerja dari rumah', 'den' => 'Rules for working from home', 'dms' => 'Peraturan bekerja dari rumah', 'screen' => 'attendance-admin', 'query' => ['tab' => 'wfh'], 'kw' => 'wfh'],
        'sites' => ['group' => 'att', 'en' => 'Client sites', 'ms' => 'Lokasi klien', 'den' => 'Places outside the office where staff may clock in', 'dms' => 'Tempat di luar pejabat untuk daftar masuk', 'screen' => 'attendance-admin', 'query' => ['tab' => 'sites'], 'kw' => 'site'],
        'arr' => ['group' => 'att', 'en' => 'Staff arrangements', 'ms' => 'Susunan staf', 'den' => 'Office, client, WFH or hybrid for each person', 'dms' => 'Pejabat, klien, WFH atau hibrid bagi setiap staf', 'screen' => 'attendance-admin', 'query' => ['tab' => 'arr'], 'kw' => 'arrangement'],
        'inc' => ['group' => 'att', 'en' => 'Incident period', 'ms' => 'Tempoh insiden', 'den' => 'Dates when clock-ins show as Unverified instead of late', 'dms' => 'Tarikh daftar masuk ditanda Tidak disahkan, bukan lewat', 'screen' => 'attendance-admin', 'kw' => 'unverified flood banjir'],
        'ts' => ['group' => 'att', 'en' => 'Timesheet categories', 'ms' => 'Kategori timesheet', 'den' => 'Categories staff choose when they log time', 'dms' => 'Kategori yang dipilih staf semasa merekod masa', 'screen' => 'timesheet-setup', 'kw' => 'category masa'],
        // Claims and payroll
        'cutoff' => ['group' => 'pay', 'en' => 'Claims cut-off day', 'ms' => 'Hari tutup tuntutan', 'den' => 'Day of the month when claims close for payroll', 'dms' => 'Hari dalam bulan tuntutan ditutup untuk gaji', 'screen' => 'claims-settings', 'kw' => 'claim cutoff'],
        'medcap' => ['group' => 'pay', 'en' => 'Medical claim limit', 'ms' => 'Had tuntutan perubatan', 'den' => 'Most one person can claim in a year', 'dms' => 'Jumlah paling banyak seorang boleh tuntut setahun', 'screen' => 'claims-settings', 'kw' => 'cap', 'yearly' => true],
        'medrec' => ['group' => 'pay', 'en' => 'Last receipt date for medical claims', 'ms' => 'Tarikh akhir resit perubatan', 'den' => 'One switch-over: receipts after this date go to the medical panel, not claims', 'dms' => 'Tukar sekali sahaja: resit selepas tarikh ini ke panel perubatan, bukan tuntutan', 'screen' => 'claims-settings', 'kw' => 'medical perubatan panel'],
        'mile' => ['group' => 'pay', 'en' => 'Mileage rate', 'ms' => 'Kadar perbatuan', 'den' => 'RM per km for car and motorcycle', 'dms' => 'RM setiap km bagi kereta dan motosikal', 'screen' => 'claims-settings', 'kw' => 'mileage'],
        'payctl' => ['group' => 'pay', 'en' => 'Payroll controls', 'ms' => 'Kawalan gaji', 'den' => 'Approval before finalising, payslip acknowledgement and HRD Corp levy', 'dms' => 'Kelulusan sebelum muktamad, pengesahan slip gaji dan levi HRD Corp', 'screen' => 'settings', 'query' => ['section' => 'features'], 'hash' => 'payroll-controls', 'kw' => 'four eyes payslip hrdf', 'pay' => true],
        'journal' => ['group' => 'pay', 'en' => 'Payroll journal account codes', 'ms' => 'Kod akaun jurnal gaji', 'den' => 'Account code for each line of the payroll journal', 'dms' => 'Kod akaun bagi setiap baris jurnal gaji', 'screen' => 'settings', 'query' => ['section' => 'profile'], 'hash' => 'payroll-journal', 'kw' => 'accounting perakaunan', 'pay' => true],
        // Organisation
        'branch' => ['group' => 'org', 'en' => 'Branches and locations', 'ms' => 'Cawangan & lokasi', 'den' => 'Address, map pin and working hours for each branch', 'dms' => 'Alamat, pin peta dan waktu kerja bagi setiap cawangan', 'screen' => 'settings', 'query' => ['section' => 'branches'], 'kw' => 'office pejabat geofence'],
        'dept' => ['group' => 'org', 'en' => 'Departments', 'ms' => 'Jabatan', 'den' => 'The departments people belong to', 'dms' => 'Jabatan tempat staf bernaung', 'screen' => 'settings', 'query' => ['section' => 'departments'], 'kw' => 'department'],
        'level' => ['group' => 'org', 'en' => 'Staff levels', 'ms' => 'Tahap staf', 'den' => 'Levels used for positions and ranking', 'dms' => 'Tahap untuk jawatan dan kedudukan', 'screen' => 'settings', 'query' => ['section' => 'staff-levels'], 'kw' => 'grade gred'],
        'etype' => ['group' => 'org', 'en' => 'Employment types', 'ms' => 'Jenis pekerjaan', 'den' => 'Permanent, contract, intern and others', 'dms' => 'Tetap, kontrak, pelatih dan lain-lain', 'screen' => 'settings', 'query' => ['section' => 'employment-types'], 'kw' => 'contract'],
        'pos' => ['group' => 'org', 'en' => 'Positions and rate bands', 'ms' => 'Jawatan & jalur kadar', 'den' => 'Position titles, maximum salary band and staff assigned', 'dms' => 'Nama jawatan, had gaji maksimum dan staf yang ditetapkan', 'screen' => 'position', 'query' => ['tab' => 'bands'], 'kw' => 'band title'],
        // People and access
        'roles' => ['group' => 'people', 'en' => 'Roles and permissions', 'ms' => 'Peranan & kebenaran', 'den' => 'Invite members, set roles and what data each can see', 'dms' => 'Jemput ahli, tetapkan peranan dan data yang boleh dilihat', 'screen' => 'roles', 'kw' => 'role permission access invite'],
        'load' => ['group' => 'people', 'en' => 'Add and import staff', 'ms' => 'Tambah & import staf', 'den' => 'Add people one by one or import a file', 'dms' => 'Tambah staf seorang demi seorang atau import fail', 'screen' => 'staff-load', 'kw' => 'csv'],
        // Dashboard and routines
        'greet' => ['group' => 'dash', 'en' => 'Dashboard greetings', 'ms' => 'Ucapan papan pemuka', 'den' => 'Greeting lines and staff suggestions waiting for approval', 'dms' => 'Ayat sapaan dan cadangan staf menunggu kelulusan', 'screen' => 'settings', 'query' => ['section' => 'greetings'], 'kw' => 'greeting'],
        'eggs' => ['group' => 'dash', 'en' => 'Dashboard easter eggs', 'ms' => 'Telur Paskah papan pemuka', 'den' => 'Small surprises on the dashboard', 'dms' => 'Kejutan kecil pada papan pemuka', 'screen' => 'settings', 'query' => ['section' => 'eggs'], 'kw' => 'egg'],
        'react' => ['group' => 'dash', 'en' => 'Reactions', 'ms' => 'Reaksi', 'den' => 'Up to ten emoji staff can react with', 'dms' => 'Sehingga sepuluh emoji untuk reaksi staf', 'screen' => 'settings', 'query' => ['section' => 'reactions'], 'kw' => 'emoji'],
        'meet' => ['group' => 'dash', 'en' => 'Management meeting', 'ms' => 'Mesyuarat pengurusan', 'den' => 'Day, time and who gets the reminder', 'dms' => 'Hari, masa dan penerima peringatan', 'screen' => 'management-meeting', 'kw' => 'meeting'],
        'recur' => ['group' => 'dash', 'en' => 'Recurring tasks', 'ms' => 'Tugasan berulang', 'den' => 'Tasks that repeat on a schedule', 'dms' => 'Tugasan yang berulang mengikut jadual', 'screen' => 'recurring', 'kw' => 'schedule jadual'],
        'ptest' => ['group' => 'dash', 'en' => 'Profile test questions', 'ms' => 'Soalan ujian profil', 'den' => 'Edit the questions in the profile test', 'dms' => 'Sunting soalan dalam ujian profil', 'screen' => 'profile-test-admin', 'kw' => 'question'],
    ];

    /**
     * Where Settings lives: /app/setup once setup is finished, its "All settings" side
     * while it is not. A fragment brings HR back to the row they came from.
     */
    public static function homeUrl(?string $rowId = null): string
    {
        $finished = CompanySetupProgress::forCurrentTenant()->completed_at !== null;
        $url = route('app.screen', $finished ? ['screen' => 'setup'] : ['screen' => 'setup', 'view' => 'settings']);

        return $rowId !== null && isset(self::ROWS[$rowId]) ? $url.'#set-'.$rowId : $url;
    }

    /**
     * The month from which the yearly jobs look at next year: 1 November, the same day the
     * HR bell (YearlySetupReminder on feat/small-improvements-2027) starts.
     */
    public const NEXT_YEAR_FROM_MONTH = 11;

    /** The year the yearly jobs look at: next year from 1 November, this year before that. */
    public static function focusYear(?CarbonInterface $today = null): int
    {
        $today ??= now();

        return self::lookingAhead($today) ? $today->year + 1 : $today->year;
    }

    /** True from 1 November: HR prepares next year. */
    public static function lookingAhead(?CarbonInterface $today = null): bool
    {
        return ($today ?? now())->month >= self::NEXT_YEAR_FROM_MONTH;
    }

    /** True from 1 November while next year has no public holiday yet (the amber reminder). */
    public static function nextYearHolidaysMissing(?CarbonInterface $today = null): bool
    {
        $today ??= now();

        return self::lookingAhead($today) && ! PublicHoliday::whereYear('date', $today->year + 1)->exists();
    }

    /**
     * The rows this viewer gets, as rows of two group cards. A row is listed when its screen
     * is switched on for the company (a module that is off reads as absent, as in the
     * sidebar); payroll rows only for the pay roles while payroll is on (Adri, 29 Dec).
     *
     * @return list<list<array{key:string,en:string,ms:string,rows:list<array<string,mixed>>}>>
     */
    public static function groups(Request $request): array
    {
        $tenant = app(CurrentTenant::class)->get();
        $features = app(FeatureManager::class);
        $seesPay = Permissions::canSeePay($request->attributes->get('tenantRole'))
            || (bool) $request->user()?->isSuperAdmin();
        $payRows = $seesPay && $features->screenAllowed($tenant, 'payroll');

        $byGroup = [];
        foreach (self::ROWS as $id => $row) {
            if ((! empty($row['pay']) && ! $payRows) || ! $features->screenAllowed($tenant, $row['screen'])) {
                continue;
            }
            $byGroup[$row['group']][] = $row + [
                'id' => $id,
                'url' => self::url($id),
                // Search reads both languages, the sub-lines and the extra words.
                'search' => mb_strtolower(implode(' ', [$row['en'], $row['ms'], $row['den'], $row['dms'], $row['kw']])),
            ];
        }

        $pairs = [];
        foreach ($payRows ? self::PAIRS_FULL : self::PAIRS_REDUCED as $pair) {
            $cards = [];
            foreach ($pair as $key) {
                if (! empty($byGroup[$key])) {
                    $cards[] = ['key' => $key, 'en' => self::GROUPS[$key][0], 'ms' => self::GROUPS[$key][1], 'rows' => $byGroup[$key], 'payNote' => $key === 'pay' && $payRows];
                }
            }
            if ($cards !== []) {
                $pairs[] = $cards;
            }
        }

        return $pairs;
    }

    /** The row a ?from_settings value names, or null for anything else. */
    public static function row(mixed $id): ?array
    {
        return is_string($id) && isset(self::ROWS[$id]) ? self::ROWS[$id] + ['id' => $id] : null;
    }

    /**
     * The link a row opens: the same screen, query and spot as today, plus the way-back key.
     */
    public static function url(string $id): string
    {
        $row = self::ROWS[$id];
        $url = route('app.screen', ['screen' => $row['screen']] + ($row['query'] ?? []) + [self::FROM => $id]);

        return isset($row['hash']) ? $url.'#'.$row['hash'] : $url;
    }
}
