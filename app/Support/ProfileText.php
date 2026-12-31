<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\HtmlString;

/**
 * Two-language text for the staff profile. Every string is drawn in both languages and the language
 * switch in the page chooses one, so nothing on the profile is left in English for a Malay reader.
 */
final class ProfileText
{
    private const MONTHS_MS = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];

    private const MONTHS_EN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** A span that shows the English or the Malay text, following the language switch. */
    public static function l(string $en, string $ms): HtmlString
    {
        $expr = "\$store.ui.lang==='en' ? ".json_encode($en).' : '.json_encode($ms);

        return new HtmlString('<span x-text="'.e($expr).'">'.e($en).'</span>');
    }

    /** A date as "3 Mac 2022" or "3 Mar 2022" (empty text when there is no date). */
    public static function date(?DateTimeInterface $date, bool $withDay = true): HtmlString
    {
        if ($date === null) {
            return new HtmlString('—');
        }
        $m = (int) $date->format('n') - 1;
        $day = $withDay ? $date->format('j').' ' : '';
        $year = ' '.$date->format('Y');

        return self::l($day.self::MONTHS_EN[$m].$year, $day.self::MONTHS_MS[$m].$year);
    }

    /** @return array{0: string, 1: string} the status in English and Malay. */
    public static function status(string $status, bool $confirmed): array
    {
        return match ($status) {
            'probation' => ['Probation', 'Percubaan'],
            'on_leave' => ['On leave', 'Bercuti'],
            'resigned' => ['Resigned', 'Berhenti'],
            default => $confirmed ? ['Confirmed', 'Disahkan'] : ['Active', 'Aktif'],
        };
    }

    /** Length of time as "4 years 9 months" / "4 tahun 9 bulan". */
    public static function span(CarbonInterface $from, ?CarbonInterface $to = null): HtmlString
    {
        $d = $from->diff($to ?? now());
        $en = trim(($d->y ? $d->y.($d->y === 1 ? ' year' : ' years').' ' : '').($d->m ? $d->m.($d->m === 1 ? ' month' : ' months') : ''));
        $ms = trim(($d->y ? $d->y.' tahun ' : '').($d->m ? $d->m.' bulan' : ''));

        return self::l($en !== '' ? $en : 'under a month', $ms !== '' ? $ms : 'kurang sebulan');
    }

    /** "6 months" / "6 bulan"; a dash when both parts are empty. */
    public static function period(?int $months, ?int $days): HtmlString
    {
        if (! $months && ! $days) {
            return new HtmlString('—');
        }
        $en = trim(($months ? $months.($months === 1 ? ' month ' : ' months ') : '').($days ? $days.($days === 1 ? ' day' : ' days') : ''));
        $ms = trim(($months ? $months.' bulan ' : '').($days ? $days.' hari' : ''));

        return self::l($en, $ms);
    }

    /** The word for a stored value (pay mode, payment term, payment method, work arrangement), in both languages. */
    public static function word(string $kind, ?string $value): HtmlString
    {
        $words = [
            'pay_mode' => ['monthly' => ['Monthly rate', 'Kadar bulanan'], 'daily' => ['Daily rate', 'Kadar harian'], 'hourly' => ['Hourly rate', 'Kadar jam']],
            'term' => ['monthly' => ['Monthly', 'Bulanan'], 'biweekly' => ['Every two weeks', 'Dua mingguan'], 'weekly' => ['Weekly', 'Mingguan'], 'daily' => ['Daily', 'Harian']],
            'method' => ['bank' => ['Bank transfer', 'Pindahan bank'], 'cash' => ['Cash', 'Tunai'], 'cheque' => ['Cheque', 'Cek']],
            'arrangement' => ['office' => ['Office', 'Pejabat'], 'client' => ['Client site', 'Tapak klien'], 'wfh' => ['Work from home', 'Kerja dari rumah'], 'hybrid' => ['Hybrid', 'Hibrid']],
        ];
        $pair = $words[$kind][$value ?? ''] ?? null;

        return $pair ? self::l($pair[0], $pair[1]) : new HtmlString('—');
    }

    /** A date as "12 Jan" / "12 Jan" with the Malay month name. */
    public static function dayMonth(?DateTimeInterface $date): HtmlString
    {
        if ($date === null) {
            return new HtmlString('—');
        }
        $m = (int) $date->format('n') - 1;

        return self::l($date->format('j').' '.self::MONTHS_EN[$m], $date->format('j').' '.self::MONTHS_MS[$m]);
    }

    /** The word for a request, task, goal or probation state (and a few related short words), in both languages. */
    public static function state(?string $value): HtmlString
    {
        $words = [
            'todo' => ['To do', 'Belum mula'], 'prog' => ['In progress', 'Sedang berjalan'], 'in_progress' => ['In progress', 'Sedang berjalan'], 'review' => ['In review', 'Dalam semakan'],
            'done' => ['Done', 'Selesai'], 'completed' => ['Completed', 'Selesai'], 'not_started' => ['Not started', 'Belum mula'],
            'approved' => ['Approved', 'Diluluskan'], 'pending' => ['Pending', 'Menunggu'], 'verified' => ['Verified', 'Disahkan pengurus'], 'submitted' => ['Submitted', 'Dihantar'],
            'rejected' => ['Rejected', 'Ditolak'], 'cancelled' => ['Cancelled', 'Dibatalkan'], 'draft' => ['Draft', 'Draf'],
            'active' => ['Active', 'Aktif'], 'confirmed' => ['Confirmed', 'Disahkan'], 'extended' => ['Extended', 'Dilanjutkan'], 'terminated' => ['Ended', 'Ditamatkan'],
            'assignment' => ['Assignment', 'Tugasan'], 'task' => ['Task', 'Tugas'], 'adhoc' => ['Ad hoc', 'Ad hoc'],
            'high' => ['High', 'Tinggi'], 'medium' => ['Medium', 'Sederhana'], 'low' => ['Low', 'Rendah'],
            'results' => ['Results', 'Hasil'], 'execution' => ['Execution', 'Pelaksanaan'], 'behaviour' => ['Behaviour', 'Tingkah laku'], 'development' => ['Development', 'Pembangunan'],
            'loan' => ['Loan', 'Pinjaman'], 'advance' => ['Advance', 'Pendahuluan'], 'overdue' => ['overdue', 'tertunggak'],
        ];
        $pair = $words[$value ?? ''] ?? null;

        return $pair ? self::l($pair[0], $pair[1]) : new HtmlString(e(ucfirst((string) $value)));
    }
}
