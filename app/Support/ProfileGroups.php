<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The staff profile's groups. The 14 old tabs (panels) are kept as sections inside 7 groups; a panel
 * is shown only when the controller's gate for it passed, and a group only when it has a shown panel.
 * Old ?tab= and &edit= links keep working through ALIASES (an old tab key opens its group and scrolls
 * to its section); anything unknown or not allowed for the viewer opens Overview with a notice.
 */
final class ProfileGroups
{
    /** group key => [English, Malay, panel keys in page order]. */
    public const GROUPS = [
        'overview' => ['Overview', 'Ringkasan', ['overview']],
        'job' => ['Job', 'Pekerjaan', ['employment', 'timeline', 'workinfo']],
        'personal' => ['Personal', 'Peribadi', ['personal', 'family', 'experience']],
        'leave' => ['Leave & attendance', 'Cuti & kehadiran', ['leave']],
        'performance' => ['Performance & tasks', 'Prestasi & tugas', ['work', 'kpi', 'performance']],
        'pay' => ['Pay & bank', 'Gaji & bank', ['bank', 'money']],
        'documents' => ['Documents', 'Dokumen', ['attachment']],
    ];

    /** panel key => [English, Malay] section title. */
    public const SECTIONS = [
        'overview' => ['Overview', 'Ringkasan'],
        'employment' => ['Job record', 'Rekod kerja'],
        'timeline' => ['Job history', 'Sejarah kerja'],
        'workinfo' => ['Workplace and assets', 'Tempat kerja dan aset'],
        'personal' => ['Identity and contact', 'Identiti dan perhubungan'],
        'family' => ['Family and emergency', 'Keluarga dan kecemasan'],
        'experience' => ['Experience and skills', 'Pengalaman dan kemahiran'],
        'leave' => ['Leave and attendance', 'Cuti dan kehadiran'],
        'work' => ['Tasks', 'Tugas'],
        'kpi' => ['KPI', 'KPI'],
        'performance' => ['Reviews and goals', 'Penilaian dan matlamat'],
        'bank' => ['Bank, tax and statutory', 'Bank, cukai dan berkanun'],
        'money' => ['Payslips, claims, loans and overtime', 'Slip gaji, tuntutan, pinjaman dan kerja lebih masa'],
        'attachment' => ['Documents', 'Dokumen'],
    ];

    /** @return array<string, string> every accepted ?tab= value => the group it opens. */
    public static function aliases(): array
    {
        $map = [];
        foreach (self::GROUPS as $group => [, , $panels]) {
            $map[$group] = $group;
            foreach ($panels as $panel) {
                $map[$panel] = $group;
            }
        }

        return $map;
    }

    /**
     * Groups that hold at least one shown panel, each with its shown panels, in page order.
     *
     * @param  array<int, string>  $shownPanels
     * @return array<string, array<int, string>>
     */
    public static function visible(array $shownPanels): array
    {
        $out = [];
        foreach (self::GROUPS as $group => [, , $panels]) {
            $shown = array_values(array_intersect($panels, $shownPanels));
            if ($shown !== []) {
                $out[$group] = $shown;
            }
        }

        return $out;
    }

    /**
     * Where an old or new ?tab= value lands for this viewer.
     *
     * @param  array<string, array<int, string>>  $visible  from visible()
     * @return array{group: string, section: ?string, notice: bool}
     */
    public static function resolve(mixed $tab, array $visible): array
    {
        if ($tab === null || $tab === '' || $tab === 'overview') {
            return ['group' => 'overview', 'section' => null, 'notice' => false];
        }
        $group = is_string($tab) ? (self::aliases()[$tab] ?? null) : null;
        // Unknown, or a group or section this viewer may not see: Overview with the notice.
        if ($group === null || ! isset($visible[$group]) || ($tab !== $group && ! in_array($tab, $visible[$group], true))) {
            return ['group' => 'overview', 'section' => null, 'notice' => true];
        }
        $section = $tab !== $group ? $tab : null;

        return ['group' => $group, 'section' => $section, 'notice' => false];
    }
}
