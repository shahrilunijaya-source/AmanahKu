<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Support\Str;

/**
 * Mock data source for the Amanahku HR platform shell + screens.
 * Ported from the design reference (fromClaudeDesign/Unijaya-HR.dc.html).
 * Replace with real Eloquent models once the data layer is built.
 */
class Amanahku
{
    /** Status/workload colour swatches. */
    public const SWATCH = [
        'green' => 'var(--success)',
        'amber' => 'var(--amber)',
        'red' => 'var(--error)',
        'grey' => 'var(--muted-soft)',
        'info' => 'var(--info)',
        'muted' => 'var(--muted-soft)',
    ];

    /** Tenants the signed-in user can access. */
    public static function tenants(): array
    {
        return [
            ['id' => 't1', 'name' => 'Unijaya Resources', 'initials' => 'UR', 'color' => '#d6232b', 'plan' => 'Enterprise', 'meta' => '4 branches · 186 employees'],
            ['id' => 't2', 'name' => 'Shell Seremban 2', 'initials' => 'SS', 'color' => '#1f8a65', 'plan' => 'Business', 'meta' => '2 branches · 142 employees'],
            ['id' => 't3', 'name' => 'Petron Tg Lumpur', 'initials' => 'PT', 'color' => '#3a6ea5', 'plan' => 'Business', 'meta' => '1 branch · 84 employees'],
        ];
    }

    public static function tenant(string $id = 't1'): array
    {
        foreach (self::tenants() as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }

        return self::tenants()[0];
    }

    /** Sidebar navigation tree. `screen` keys map to named routes. */
    public static function nav(): array
    {
        // Grouped into sections for the sidebar. Each top-level item carries a
        // `section` / `section_ms` tag; the sidebar renders one collapsible group
        // per section (see partials/sidebar.blade.php). Order here defines both the
        // section order and the item order within each section.
        //
        // Sections are named for what a person is trying to do, not for which module
        // owns the screen: "My Work" is your own week, "Company" is the people and the shape of
        // the company around you. A section whose every item is hidden (module off, or role
        // gate) simply does not render, so with the current six shipped modules a user
        // sees five sections rather than the eight this list defines. The extra
        // sections exist so a revived module has somewhere sensible to land.
        $s = fn (string $en, string $ms, array $item) => array_merge(['section' => $en, 'section_ms' => $ms], $item);

        return [
            // ── Overview ──────────────────────────────────────────────────────
            $s('Overview', 'Ringkasan', ['id' => 'dash', 'label' => 'Dashboard', 'label_ms' => 'Papan Pemuka', 'icon' => 'M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z']),

            // ── My Work ───────────────────────────────────────────────────────
            // Your own working week, in the order of a working day. Attendance,
            // T.A.A. and Timesheet used to be reachable ONLY from the quick-actions
            // dock, which meant they vanished whenever the sidebar was collapsed.
            // They are ordinary nav rows now; the dock reports state and nothing else.
            $s('My Work', 'Kerja Saya', ['id' => 'attendance', 'label' => 'Attendance', 'label_ms' => 'Kehadiran', 'icon' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM12 7v5l3 2']),
            $s('My Work', 'Kerja Saya', ['id' => 'board', 'label' => 'T.A.A.', 'label_ms' => 'T.A.A.', 'icon' => 'M3 3h18v18H3zM9 3v18M15 3v18']),
            $s('My Work', 'Kerja Saya', ['id' => 'timesheets', 'label' => 'Timesheet', 'label_ms' => 'Lembaran Masa', 'icon' => 'M3 3v18h18M7 14h3v3H7zM13 9h3v8h-3z']),
            $s('My Work', 'Kerja Saya', ['id' => 'leave', 'label' => 'My Leave', 'label_ms' => 'Cuti Saya', 'icon' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z']),
            $s('My Work', 'Kerja Saya', ['id' => 'claims', 'label' => 'My Claims', 'label_ms' => 'Tuntutan Saya', 'icon' => 'M5 2v20l2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1z']),
            // A personal page, so it sits with the other personal pages. The five pay-only
            // pages are in Payroll & Claims; the `payroll` slug still redirects (AppController).
            $s('My Work', 'Kerja Saya', ['id' => 'payroll-my', 'label' => 'My Payroll', 'label_ms' => 'Gaji Saya', 'icon' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M16 13H8M16 17H8M10 9H8']),
            $s('My Work', 'Kerja Saya', ['id' => 'documents', 'label' => 'Documents', 'label_ms' => 'Dokumen', 'icon' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M16 13H8M16 17H8M10 9H8']),
            $s('My Work', 'Kerja Saya', ['id' => 'memos', 'label' => 'Memos', 'label_ms' => 'Memo', 'icon' => 'M3 11v3a1 1 0 0 0 1 1h3l6 4V6L7 10H4a1 1 0 0 0-1 1zM17 9a4 4 0 0 1 0 7M20 6a8 8 0 0 1 0 13']),
            $s('My Work', 'Kerja Saya', ['id' => 'overtime', 'label' => 'Overtime', 'label_ms' => 'Kerja Lebih Masa', 'icon' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM12 6v6l4 2M12 2v2M2 12h2']),
            $s('My Work', 'Kerja Saya', ['id' => 'expenses', 'label' => 'Expense Reports', 'label_ms' => 'Laporan Perbelanjaan', 'icon' => 'M9 14l6-6M9 8h.01M15 14h.01M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z']),
            $s('My Work', 'Kerja Saya', ['id' => 'travel', 'label' => 'Travel', 'label_ms' => 'Perjalanan', 'icon' => 'M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z']),
            $s('My Work', 'Kerja Saya', ['id' => 'roster', 'label' => 'Roster', 'label_ms' => 'Jadual Syif', 'icon' => 'M8 2v3M16 2v3M3.5 9.5h17M5 5h14a1.5 1.5 0 0 1 1.5 1.5V19A1.5 1.5 0 0 1 19 20.5H5A1.5 1.5 0 0 1 3.5 19V6.5A1.5 1.5 0 0 1 5 5Z']),
            $s('My Work', 'Kerja Saya', ['id' => 'shiftswap', 'label' => 'Shift Swaps', 'label_ms' => 'Pertukaran Syif', 'icon' => 'M16 3h5v5M21 3l-7 7M8 21H3v-5M3 21l7-7']),

            // ── Approvals ─────────────────────────────────────────────────────
            // Other people's requests, never your own. Who sees each row is NOT a role list:
            // `gate` names the same server test the page itself uses (BuildsNav::navGates),
            // so a staff member with direct reports keeps the leave and timesheet queues.
            $s('Approvals', 'Kelulusan', ['id' => 'approvals-leave', 'gate' => 'review-leave', 'label' => 'Leave', 'label_ms' => 'Cuti', 'icon' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zM9 16l2 2 4-4']),
            $s('Approvals', 'Kelulusan', ['id' => 'approvals-claims', 'gate' => 'review-claims', 'label' => 'Claims', 'label_ms' => 'Tuntutan', 'icon' => 'M5 2v20l2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1z']),
            $s('Approvals', 'Kelulusan', ['id' => 'approvals-timesheet', 'gate' => 'review-timesheet', 'label' => 'Timesheet', 'label_ms' => 'Lembaran Masa', 'icon' => 'M3 3v18h18M7 14h3v3H7zM13 9h3v8h-3z']),

            // ── Company ───────────────────────────────────────────────────────
            // The people you are responsible for, and the queues they create. Hidden
            // wholesale from a plain employee by BuildsNav::navModel; the screens stay
            // server-gated regardless of what the nav shows.
            $s('Company', 'Syarikat', ['id' => 'directory', 'label' => 'Employees', 'label_ms' => 'Pekerja', 'icon' => 'M17 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9.5 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M23 21v-2a4 4 0 0 0-3-3.87M16.5 3.13a4 4 0 0 1 0 7.75']),
            $s('Company', 'Syarikat', ['id' => 'orgchart', 'label' => 'Organisation Chart', 'label_ms' => 'Carta Organisasi', 'icon' => 'M9 3h6v3H9zM3 18h4v3H3zM17 18h4v3h-4zM12 6v4M5 18v-3a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v3']),
            $s('Company', 'Syarikat', ['id' => 'calendar', 'label' => 'Company Calendar', 'label_ms' => 'Kalendar Syarikat', 'icon' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zM9 16l2 2 4-4']),
            $s('Company', 'Syarikat', ['id' => 'progression', 'label' => 'Progression', 'label_ms' => 'Kemajuan Kerjaya', 'icon' => 'M12 20V10M18 20V4M6 20v-4', 'roles' => ['management', 'hr']]),
            // Verify/approve queues + the company ledger now live as role-aware tabs on the
            // Claims screen itself (My Work), so there is no separate My Team entry. The
            // `claim-approvals` slug still resolves to that screen for old deep links.
            $s('Company', 'Syarikat', ['id' => 'probation', 'label' => 'Probation', 'label_ms' => 'Percubaan', 'icon' => 'M12 8v4l3 3M3.05 11a9 9 0 1 1 .5 4M3 4v4h4']),
            $s('Company', 'Syarikat', ['id' => 'cases', 'label' => 'Cases', 'label_ms' => 'Kes', 'icon' => 'M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6l8-4zM9 12l2 2 4-4']),
            $s('Company', 'Syarikat', ['id' => 'perf', 'label' => 'Performance', 'label_ms' => 'Prestasi', 'icon' => 'M23 6l-9.5 9.5-5-5L1 18M17 6h6v6', 'children' => [
                ['id' => 'kpi', 'label' => 'KPI', 'label_ms' => 'KPI'],
                ['id' => 'achievements', 'label' => 'Achievements', 'label_ms' => 'Pencapaian'],
                ['id' => 'reviews', 'label' => 'Reviews', 'label_ms' => 'Semakan'],
                ['id' => 'goals', 'label' => 'Goals & OKRs', 'label_ms' => 'Matlamat & OKR'],
                ['id' => 'skills', 'label' => 'Skills Matrix', 'label_ms' => 'Matriks Kemahiran'],
            ]]),
            $s('Company', 'Syarikat', ['id' => 'workload', 'label' => 'AI Workforce Intel', 'label_ms' => 'Risikan Tenaga Kerja AI', 'icon' => 'M12 3l1.9 4.6L18.5 9.5 13.9 11.4 12 16l-1.9-4.6L5.5 9.5l4.6-1.9zM19 15l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z']),

            // ── The Playground ────────────────────────────────────────────────
            // Renamed from "Learning" and given Events (CR-16). Same label in BM, on
            // purpose: it is a name, not a word to translate.
            $s('The Playground', 'The Playground', ['id' => 'knowledge-bank', 'label' => 'Knowledge Bank', 'label_ms' => 'Bank Pengetahuan', 'icon' => 'M9 21h6M12 3a6 6 0 0 0-6 6c0 2.22 1.21 4.16 3 5.2V17a1 1 0 0 0 1 1h4a1 1 0 0 0 1-1v-2.8c1.79-1.04 3-2.98 3-5.2a6 6 0 0 0-6-6z']),
            $s('The Playground', 'The Playground', ['id' => 'tot', 'label' => 'TOT Sessions', 'label_ms' => 'Sesi TOT', 'icon' => 'M3 3v18h18M7 14l4-4 3 3 5-6']),
            $s('The Playground', 'The Playground', ['id' => 'events', 'label' => 'Events', 'label_ms' => 'Acara', 'icon' => 'M8 2v4M16 2v4M3 9h18M5 4h14a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zM12 14h.01M16 14h.01M8 18h.01M12 18h.01']),
            $s('The Playground', 'The Playground', ['id' => 'training', 'label' => 'Training', 'label_ms' => 'Latihan', 'icon' => 'M4 19.5A2.5 2.5 0 0 1 6.5 17H20M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5z']),
            $s('The Playground', 'The Playground', ['id' => 'learning', 'label' => 'Learning Library', 'label_ms' => 'Pustaka Pembelajaran', 'icon' => 'M22 10v6M2 10l10-5 10 5-10 5zM6 12v5c3 3 9 3 12 0v-5']),
            $s('The Playground', 'The Playground', ['id' => 'handbook', 'label' => 'Handbook', 'label_ms' => 'Buku Panduan', 'icon' => 'M2 3h7a3 3 0 0 1 3 3v15a2.5 2.5 0 0 0-2.5-2.5H2zM22 3h-7a3 3 0 0 0-3 3v15a2.5 2.5 0 0 1 2.5-2.5H22z']),
            // CR-14b: monthly awards — everyone, so no `roles` key. The "Select" tab
            // inside the screen is what's gated to PM and above.
            $s('The Playground', 'The Playground', ['id' => 'awards', 'label' => 'Awards', 'label_ms' => 'Anugerah', 'icon' => 'M12 15a6 6 0 1 0 0-12 6 6 0 0 0 0 12zM8.5 14L7 22l5-3 5 3-1.5-8']),
            // CR-24: Big Deal Alerts archive, everyone reads it, no `roles` key.
            $s('The Playground', 'The Playground', ['id' => 'wins', 'label' => 'Wins', 'label_ms' => 'Kejayaan', 'icon' => 'M12 2l2.4 6.6L21 9l-5 4.6L17.4 21 12 17.3 6.6 21 8 13.6 3 9l6.6-.4z']),
            // CR-22: Amanahku Wrapped, own story only, everyone reads it, no `roles` key.
            $s('The Playground', 'The Playground', ['id' => 'wrapped', 'label' => 'Wrapped', 'label_ms' => 'Wrapped', 'icon' => 'M4 4h16v16H4z M8 8h8v8H8z']),
            // CR-25: weekly anonymous poll, everyone reads and votes, no `roles` key
            // (publishing itself is gated to hr/director inside PlotTwistController).
            $s('The Playground', 'The Playground', ['id' => 'plot-twist', 'label' => 'Plot Twist', 'label_ms' => 'Plot Twist', 'icon' => 'M16 3h5v5M8 3H3v5M3 16v5h5M21 16v5h-5M4 4l7 7M20 4l-7 7']),
            // CR-26: optional non-KPI challenges, everyone reads/suggests/completes, no
            // `roles` key (curating is gated to hr/director inside SideQuestController).
            $s('The Playground', 'The Playground', ['id' => 'side-quests', 'label' => 'Side Quests', 'label_ms' => 'Side Quests', 'icon' => 'M12 8v8M8 12h8M12 2l2.4 6.6L21 9l-5 4.6L17.4 21 12 17.3 6.6 21 8 13.6 3 9l6.6-.4z']),
            // 'profile-test' has no sidebar row (CR-15): it is reached from the dashboard's
            // 'My working style' card and from the profile page. The screen itself stays.

            // ── Workplace ─────────────────────────────────────────────────────
            $s('Workplace', 'Tempat Kerja', ['id' => 'rooms', 'label' => 'Room Booking', 'label_ms' => 'Tempahan Bilik', 'icon' => 'M3 21h18M5 21V7l8-4v18M19 21V11l-6-4M9 9h.01M9 12h.01M9 15h.01M9 18h.01']),
            $s('Workplace', 'Tempat Kerja', ['id' => 'vehicles', 'label' => 'Vehicle Booking', 'label_ms' => 'Tempahan Kenderaan', 'icon' => 'M5 17h14M5 17a2 2 0 1 0 4 0M5 17a2 2 0 1 1 4 0m6 0a2 2 0 1 0 4 0m-4 0a2 2 0 1 1 4 0M3 17V9l2-4h10l3 4h1a2 2 0 0 1 2 2v6M3 9h15']),
            $s('Workplace', 'Tempat Kerja', ['id' => 'assets', 'label' => 'Assets', 'label_ms' => 'Aset', 'icon' => 'M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z']),
            $s('Workplace', 'Tempat Kerja', ['id' => 'shared-resources', 'label' => 'Shared Resources', 'label_ms' => 'Sumber Bersama', 'icon' => 'M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4']),

            // The project register — readable by everyone (no `roles` key), written by
            // manager/management/HR (gated in ProjectController). Its own row:
            // a shared company reference list, not personal work.
            $s('Projects', 'Projek', ['id' => 'projects', 'label' => 'Projects', 'label_ms' => 'Projek', 'icon' => 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z']),

            // ── Office Requests (CR-21) ──────────────────────────────────────
            // A new top-level section, per the spec's own words ("new top-level left-panel
            // item, below Workplace") — not a Workplace child. Single item, no module gate
            // (see docs/build/OPEN.md S14 entry): always on, like the other un-toggleable
            // core surfaces.
            $s('Office Requests', 'Permintaan Pejabat', ['id' => 'office-requests', 'label' => 'Office Requests', 'label_ms' => 'Permintaan Pejabat', 'icon' => 'M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94z']),

            // Own row, as staff already had it; a ticket tool is not a report.
            $s('Helpdesk', 'Helpdesk', ['id' => 'helpdesk', 'label' => 'Helpdesk', 'label_ms' => 'Helpdesk', 'icon' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8M4.93 4.93l4.24 4.24M14.83 14.83l4.24 4.24M14.83 9.17l4.24-4.24']),

            // ── Payroll & Claims ──────────────────────────────────────────────
            // The five pay pages (HR, director) and the company claims ledger and settings
            // (HR, director, management), flat. A person's own payslips are in My Work.
            $s('Payroll & Claims', 'Gaji & Tuntutan', ['id' => 'payroll-transaction', 'label' => 'Transaction', 'label_ms' => 'Transaksi', 'icon' => 'M8 3L4 7l4 4M4 7h16M16 21l4-4-4-4M20 17H4', 'pay' => true]),
            $s('Payroll & Claims', 'Gaji & Tuntutan', ['id' => 'payroll-process', 'label' => 'Process', 'label_ms' => 'Proses', 'icon' => 'M23 4v6h-6M1 20v-6h6M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15', 'pay' => true]),
            $s('Payroll & Claims', 'Gaji & Tuntutan', ['id' => 'payroll-review', 'label' => 'Payroll Review', 'label_ms' => 'Semakan Gaji', 'icon' => 'M9 11l3 3L22 4M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11', 'pay' => true]),
            $s('Payroll & Claims', 'Gaji & Tuntutan', ['id' => 'payroll-payment', 'label' => 'Payment', 'label_ms' => 'Pembayaran', 'icon' => 'M3 5h18a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zM1 10h22', 'pay' => true]),
            $s('Payroll & Claims', 'Gaji & Tuntutan', ['id' => 'payroll-form', 'label' => 'Form', 'label_ms' => 'Borang', 'icon' => 'M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 2h6v4H9z', 'pay' => true]),
            $s('Payroll & Claims', 'Gaji & Tuntutan', ['id' => 'claims-all', 'label' => 'All Claims', 'label_ms' => 'Semua Tuntutan', 'icon' => 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01', 'roles' => ['management', 'hr']]),
            $s('Payroll & Claims', 'Gaji & Tuntutan', ['id' => 'claims-settings', 'label' => 'Claims Settings', 'label_ms' => 'Tetapan Tuntutan', 'icon' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-2.82 1.17V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 7 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 3.6 15a1.65 1.65 0 0 0-1.6-1H2a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6V4a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9c.26.6.84 1 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z', 'roles' => ['management', 'hr']]),

            $s('Pay & Benefits', 'Gaji & Faedah', ['id' => 'loans', 'label' => 'Loans & Advances', 'label_ms' => 'Pinjaman & Pendahuluan', 'icon' => 'M12 1v22M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6']),
            $s('Pay & Benefits', 'Gaji & Faedah', ['id' => 'pettycash', 'label' => 'Petty Cash', 'label_ms' => 'Wang Runcit', 'icon' => 'M2 7a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2zM12 12h.01M6 9v6M18 9v6']),
            $s('Pay & Benefits', 'Gaji & Faedah', ['id' => 'benefits', 'label' => 'Benefits', 'label_ms' => 'Faedah', 'icon' => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10zM9.5 11l1.7 1.7L14.5 9']),
            $s('Pay & Benefits', 'Gaji & Faedah', ['id' => 'wellness', 'label' => 'Wellness & EAP', 'label_ms' => 'Kesihatan & EAP', 'icon' => 'M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l1 1.1L12 21l7.8-7.5 1-1.1a5.5 5.5 0 0 0 0-7.8z']),

            // ── Talent & Growth ───────────────────────────────────────────────
            $s('Talent & Growth', 'Bakat & Pembangunan', ['id' => 'recruitment', 'label' => 'Recruitment', 'label_ms' => 'Pengambilan', 'icon' => 'M20 7h-4V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2M10 5h4v2h-4z']),
            $s('Talent & Growth', 'Bakat & Pembangunan', ['id' => 'referrals', 'label' => 'Referrals', 'label_ms' => 'Rujukan', 'icon' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M19 8v6M22 11h-6']),
            // Resignation + exit clearance share one module (module.offboarding);
            // grouped so the two halves of a departure sit under one nav entry.
            $s('Talent & Growth', 'Bakat & Pembangunan', ['id' => 'offboarding', 'label' => 'Offboarding', 'label_ms' => 'Offboarding', 'icon' => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9', 'children' => [
                ['id' => 'resignation', 'label' => 'Resignations', 'label_ms' => 'Perletakan Jawatan'],
                ['id' => 'offboarding', 'label' => 'Exit Clearance', 'label_ms' => 'Pelepasan Keluar'],
            ]]),

            // ── Compliance & Docs ─────────────────────────────────────────────
            $s('Compliance & Docs', 'Pematuhan & Dokumen', ['id' => 'compliance', 'label' => 'Compliance & Licenses', 'label_ms' => 'Pematuhan & Lesen', 'icon' => 'M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6l8-4zM12 8v4M12 16h.01']),

            // ── Reports (and the two company-voice pages) ───────────────────────────────────────────
            $s('Reports', 'Laporan', ['id' => 'surveys', 'label' => 'Surveys', 'label_ms' => 'Tinjauan', 'icon' => 'M3 3v18h18M8 17V9M13 17V5M18 17v-6']),
            $s('Reports', 'Laporan', ['id' => 'ideas', 'label' => 'Suggestion Box', 'label_ms' => 'Peti Cadangan', 'icon' => 'M9 18h6M10 22h4M12 2a7 7 0 0 0-4 12.7c.6.5 1 1.3 1 2.1V17h6v-.2c0-.8.4-1.6 1-2.1A7 7 0 0 0 12 2z']),

            // The report pages, flat. Hidden from plain employees in BuildsNav::navModel and
            // server-gated in AppController::screen via canSeeAll (Audit Logs: pay roles). The
            // /app/oversight landing page of cards stays, with no row of its own.
            $s('Reports', 'Laporan', ['id' => 'reports', 'label' => 'Workforce Reports', 'label_ms' => 'Laporan Tenaga Kerja', 'icon' => 'M21.21 15.89A10 10 0 1 1 8 2.83M22 12A10 10 0 0 0 12 2v10z']),
            $s('Reports', 'Laporan', ['id' => 'attendance-report', 'label' => 'Attendance Reports', 'label_ms' => 'Laporan Kehadiran', 'icon' => 'M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M8.5 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M17 11l2 2 4-4']),
            $s('Reports', 'Laporan', ['id' => 'leave-report', 'label' => 'Leave Reports', 'label_ms' => 'Laporan Cuti', 'icon' => 'M19 4H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2zM16 2v4M8 2v4M3 10h18M10 14l4 4M14 14l-4 4']),
            $s('Reports', 'Laporan', ['id' => 'timesheet-reports', 'label' => 'Timesheet Reports', 'label_ms' => 'Laporan Lembaran Masa', 'icon' => 'M12 22a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM12 10v4l2 2M10 2h4M12 2v4']),
            $s('Reports', 'Laporan', ['id' => 'profile-test-results', 'label' => 'Profile Test Results', 'label_ms' => 'Keputusan Ujian Profil', 'icon' => 'M12 15a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM8.21 13.89L7 23l5-3 5 3-1.21-9.12']),
            $s('Reports', 'Laporan', ['id' => 'audit', 'label' => 'Audit Logs', 'label_ms' => 'Log Audit', 'icon' => 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01', 'pay' => true]),

            // ── Administration ────────────────────────────────────────────────
            // Flat, NOT a wrapping "Administration" group: the section header is already
            // "Administration", so a same-named collapsible group beneath it was redundant.
            // Each screen is its own section-level link (like the leaf items under Time &
            // People). All privileged — gated per item via `roles` (management / hr).
            //
            // Trimmed to the daily-ops screens only. The one-time CONFIG screens (Company
            // Settings, Attendance/Leave/Timesheet Setup, Position & Manday Rates) are NOT
            // listed here — they are steps of the Company Setup wizard ('setup' screen,
            // SetupController) and are edited there via each step's "Edit" button. Their
            // routes/screens still exist (wizard iframe + direct URL); only the redundant
            // sidebar links were removed. Add them back here if a screen needs standalone
            // ongoing access. What stays: the wizard, plus the two things HR does after
            // launch (add staff, assign roles) and the Profile Test Editor (not in the wizard).
            $s('Administration', 'Pentadbiran', ['id' => 'setup', 'label' => 'Company Setup', 'label_ms' => 'Persediaan Syarikat', 'roles' => ['management', 'hr'], 'icon' => 'M3 21h18M5 21V7l8-4v18M19 21V11l-6-4M9 9h.01M9 12h.01M9 15h.01M9 18h.01']),
            // Staff loading bay — add one, bulk-import CSV, provision logins. The
            // People → Employees directory is view-only; data entry lives here.
            $s('Administration', 'Pentadbiran', ['id' => 'staff-load', 'label' => 'Add & Import Staff', 'label_ms' => 'Tambah & Import Staf', 'roles' => ['management', 'hr'], 'icon' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M19 8v6M22 11h-6']),
            $s('Administration', 'Pentadbiran', ['id' => 'roles', 'label' => 'Roles & Permissions', 'label_ms' => 'Peranan & Kebenaran', 'roles' => ['management', 'hr'], 'icon' => 'M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6l8-4zM9 12l2 2 4-4']),
            // CR-18: recurring schedules are ongoing HR work, not a setup step.
            $s('Administration', 'Pentadbiran', ['id' => 'recurring', 'label' => 'Recurring Tasks', 'label_ms' => 'Tugasan Berulang', 'roles' => ['management', 'hr'], 'icon' => 'M21 12a9 9 0 1 1-3-6.7M21 3v6h-6']),
            // CR-34: meeting day/time, reminder recipients and the HR pause.
            $s('Administration', 'Pentadbiran', ['id' => 'management-meeting', 'label' => 'Management Meeting', 'label_ms' => 'Mesyuarat Pengurusan', 'roles' => ['management', 'hr'], 'icon' => 'M12 8v4l3 3M12 2a10 10 0 1 0 .0001 0z']),
            $s('Administration', 'Pentadbiran', ['id' => 'profile-test-admin', 'label' => 'Profile Test Editor', 'label_ms' => 'Editor Ujian Profil', 'roles' => ['management', 'hr'], 'icon' => 'M9 2h6a1 1 0 0 1 1 1v2H8V3a1 1 0 0 1 1-1zM8 4H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2']),
        ];
    }

    /**
     * One icon per sidebar section, keyed by the English section name used in
     * nav(). The desktop sidebar is a column of section rows now — the screens
     * themselves live in the hover panel — so a section needs a glyph of its own;
     * items already carry theirs. Falls back to a plain dot for a section added to
     * nav() without a matching entry here, so the row still renders.
     */
    public static function sectionIcon(string $section): string
    {
        return [
            'Overview' => 'M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z',
            'My Work' => 'M20 7h-3V5a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v2H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2M9 5h6v2H9z',
            'Company' => 'M4 21V5a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v16M14 9h5a1 1 0 0 1 1 1v11M3 21h18M8 8h2M8 12h2M8 16h2',
            'Approvals' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM8 12l3 3 5-6',
            'Projects' => 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
            'Helpdesk' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM5.6 5.6l3.9 3.9M14.5 14.5l3.9 3.9M18.4 5.6l-3.9 3.9M9.5 14.5l-3.9 3.9',
            'Payroll & Claims' => 'M5 6h14a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2zM3 10h18M16 14.5h2',
            'Reports' => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
            'Workplace' => 'M3 21h18M5 21V7l8-4v18M19 21V11l-6-4M9 9h.01M9 12h.01M9 15h.01M9 18h.01',
            'Office Requests' => 'M8 4h8a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zM9 4h6v3H9zM9 12h6M9 16h4',
            'Pay & Benefits' => 'M2 7a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2zM12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6M6 8v8M18 8v8',
            'Talent & Growth' => 'M12 3l9 5-9 5-9-5zM5 11v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5',
            'The Playground' => 'M12 3l1.9 4.6 4.6 1.9-4.6 1.9L12 16l-1.9-4.6L5.5 9.5l4.6-1.9zM19 15l.7 1.8 1.8.7-1.8.7-.7 1.8-.7-1.8-1.8-.7 1.8-.7zM5 17l.6 1.4 1.4.6-1.4.6L5 21l-.6-1.4L3 19l1.4-.6z',
            'Compliance & Docs' => 'M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6l8-4zM9 12l2 2 4-4',
            'Administration' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z',
        ][$section] ?? 'M12 12h.01';
    }

    /**
     * Persona definitions for the dashboard view switcher. Labelled by the SCOPE
     * each view covers rather than by the job title behind it, because that is the
     * question the tabs answer: whose week am I looking at?
     *
     *   Me       your own dashboard
     *   My team  your department
     *   Company  the whole workforce
     *
     * 'management' and 'hr' both carry the Company label and are never offered
     * together: personasFor() keeps only the viewer's own top-tier persona, so HR
     * lands on the HR dashboard and management on the management one. That is what
     * collapses the old four tabs to three without merging two different dashboards.
     */
    public static function personas(): array
    {
        return [
            ['id' => 'employee', 'label' => 'Me', 'label_ms' => 'Saya'],
            ['id' => 'manager', 'label' => 'My team', 'label_ms' => 'Pasukan saya'],
            ['id' => 'management', 'label' => 'Company', 'label_ms' => 'Syarikat'],
            ['id' => 'hr', 'label' => 'Company', 'label_ms' => 'Syarikat'],
        ];
    }

    /**
     * Which personas a role may PREVIEW in the switcher. Preview is a downward
     * courtesy, never an upward or sideways one: a manager may look at the employee
     * and manager views, but must not preview the management or HR dashboards (their
     * elevated stats and queues). Pass the effectiveRole() value (director already
     * collapsed to management). This is the whitelist that closes AK-AUTHZ-02 — both
     * the visible tabs and the switch guard read from it.
     *
     * Management and HR each keep their OWN top-tier persona and no longer preview
     * each other's. Previously both could open all four tabs, which is how the
     * switcher grew a fourth tab nobody could name. Three tabs now: Me, My team,
     * Company, where Company resolves to whichever top-tier dashboard is yours.
     *
     * @var array<string, array<int, string>>
     */
    public const PERSONA_ACCESS = [
        'employee' => ['employee'],
        'manager' => ['employee', 'manager'],
        'management' => ['employee', 'manager', 'management'],
        'hr' => ['employee', 'manager', 'hr'],
    ];

    /** Persona ids a role is allowed to preview (employee-only fallback for unknown roles). */
    public static function personaIdsFor(string $role): array
    {
        return self::PERSONA_ACCESS[$role] ?? ['employee'];
    }

    /** Persona switcher tabs filtered to what $role may preview. */
    public static function personasFor(string $role): array
    {
        $allowed = self::personaIdsFor($role);

        return array_values(array_filter(
            self::personas(),
            fn (array $p): bool => in_array($p['id'], $allowed, true),
        ));
    }

    public static function roleLabel(string $persona): string
    {
        return [
            'employee' => 'Employee',
            'manager' => 'Department Manager',
            'management' => 'Senior Management',
            'hr' => 'HR Admin',
        ][$persona] ?? 'Employee';
    }

    /** Per-screen page title, subtitle and breadcrumb trail. */
    public static function page(string $screen): array
    {
        $pages = [
            // Title/sub here are placeholders only — dashHeading() overrides them per
            // persona (see AppController::screen). This entry survives for the crumb.
            'dash' => ['title' => 'Dashboard', 'title_ms' => 'Papan Pemuka', 'sub' => '', 'sub_ms' => '', 'crumb' => ['Dashboard']],
            'changelog' => ['title' => 'Changelog', 'title_ms' => 'Log Perubahan', 'sub' => "What's new in Amanahku.", 'sub_ms' => 'Apa yang baharu dalam Amanahku.', 'crumb' => ['Changelog']],
            'directory' => ['title' => 'Employee Directory', 'title_ms' => 'Direktori Pekerja', 'sub' => 'Everyone in the company, across all branches and departments.', 'sub_ms' => 'Semua orang dalam syarikat, merangkumi semua cawangan dan jabatan.', 'crumb' => ['Company', 'Employees']],
            'profile' => ['title' => 'Nurul Iman binti Hassan', 'title_ms' => 'Nurul Iman binti Hassan', 'sub' => 'Senior HR Executive · People & Culture · Petaling Jaya HQ', 'sub_ms' => 'Eksekutif Kanan HR · People & Culture · Ibu Pejabat Petaling Jaya', 'crumb' => ['Company', 'Employees', 'Nurul Iman']],
            'board' => ['title' => 'Tasks, Assignments & Adhoc', 'title_ms' => 'Tugasan, Penugasan & Adhoc', 'sub' => 'Plan, assign and review work across your team.', 'sub_ms' => 'Rancang, agih dan semak kerja seluruh pasukan anda.', 'crumb' => ['My Work', 'Board']],
            'team-board' => ['title' => 'Team Board — All Tasks', 'title_ms' => 'Papan Pasukan — Semua Tugasan', 'sub' => 'Every staff member\'s tasks, assignments and adhoc work — company-wide.', 'sub_ms' => 'Tugasan, penugasan dan kerja adhoc setiap staf — seluruh syarikat.', 'crumb' => ['My Work', 'Team Board']],
            'timesheets' => ['title' => 'Timesheets', 'title_ms' => 'Lembaran Masa', 'sub' => 'Allocate your week by % across projects, then submit it.', 'sub_ms' => 'Peruntukkan minggu anda mengikut % merentas projek, kemudian hantar.', 'crumb' => ['My Work', 'Timesheets']],
            'learning' => ['title' => 'Learning Library', 'title_ms' => 'Pustaka Pembelajaran', 'sub' => 'Browse courses, enrol and track your progress.', 'sub_ms' => 'Layari kursus, daftar dan jejak kemajuan anda.', 'crumb' => ['Learning Library']],
            'skills' => ['title' => 'Skills Matrix', 'title_ms' => 'Matriks Kemahiran', 'sub' => 'Self-rate competencies; managers verify and spot team gaps.', 'sub_ms' => 'Nilai sendiri kompetensi; pengurus mengesahkan dan mengesan jurang pasukan.', 'crumb' => ['Performance', 'Skills Matrix']],
            'referrals' => ['title' => 'Employee Referrals', 'title_ms' => 'Rujukan Pekerja', 'sub' => 'Refer candidates to open roles and track referral bonuses.', 'sub_ms' => 'Rujuk calon kepada jawatan kosong dan jejak bonus rujukan.', 'crumb' => ['Referrals']],
            'workload' => ['title' => 'AI Workforce Intelligence', 'title_ms' => 'AI Workforce Intelligence', 'sub' => 'Capacity, risk and recommended actions across the workforce.', 'sub_ms' => 'Kapasiti, risiko dan tindakan disyorkan merentas tenaga kerja.', 'crumb' => ['AI Workforce Intelligence']],
            'attendance' => ['title' => 'Attendance', 'title_ms' => 'Kehadiran', 'sub' => 'Clock in to start your day. Location captured at check-in only.', 'sub_ms' => 'Daftar masuk untuk mulakan hari anda. Lokasi direkod ketika daftar masuk sahaja.', 'crumb' => ['Attendance']],
            'attendance-admin' => ['title' => 'Attendance Setup', 'title_ms' => 'Tetapan Kehadiran', 'sub' => 'Geofences, client sites and work arrangements that drive attendance rules.', 'sub_ms' => 'Geofence, lokasi klien dan susunan kerja yang memacu peraturan kehadiran.', 'crumb' => ['Administration', 'Attendance Setup']],
            'attendance-report' => ['title' => 'Attendance Reports', 'title_ms' => 'Laporan Kehadiran', 'sub' => 'One row per person per working day, clocked in or not.', 'sub_ms' => 'Satu baris bagi setiap pekerja setiap hari bekerja, clock in atau tidak.', 'crumb' => ['Reports', 'Attendance Reports']],
            'leave-report' => ['title' => 'Leave Reports', 'title_ms' => 'Laporan Cuti', 'sub' => 'Leave taken by type and by person, with unplanned (emergency) leave flagged.', 'sub_ms' => 'Cuti diambil mengikut jenis dan individu, dengan cuti kecemasan (tidak dirancang) ditandakan.', 'crumb' => ['Reports', 'Leave Reports']],
            'recurring' => ['title' => 'Recurring Tasks', 'title_ms' => 'Tugasan Berulang', 'sub' => 'Standing responsibilities that put a card on someone\'s board every period, owner and due date included.', 'sub_ms' => 'Tanggungjawab tetap yang meletakkan kad di papan seseorang setiap tempoh, lengkap dengan pemilik dan tarikh akhir.', 'crumb' => ['Administration', 'Recurring Tasks']],
            'management-meeting' => ['title' => 'Management Meeting', 'title_ms' => 'Mesyuarat Pengurusan', 'sub' => 'When the Friday meeting is, who gets the "update Track" task and reminder, and pausing both for company-wide leave.', 'sub_ms' => 'Bila mesyuarat Jumaat diadakan, siapa menerima tugasan dan peringatan "kemas kini Track", dan menjeda kedua-duanya untuk cuti seluruh syarikat.', 'crumb' => ['Administration', 'Management Meeting']],
            'leave-setup' => ['title' => 'Leave Setup', 'title_ms' => 'Tetapan Cuti', 'sub' => 'Set the rules for each leave type: how many days a year, what happens to unused days, and how staff apply.', 'sub_ms' => 'Tetapkan peraturan setiap jenis cuti: berapa hari setahun, apa jadi pada baki yang tidak habis, dan cara staf memohon.', 'crumb' => ['Administration', 'Leave Setup']],
            'position' => ['title' => 'Position & Manday Rates', 'title_ms' => 'Jawatan & Kadar Manday', 'sub' => 'Salary bands per position — drive manday/manhour costing on timesheets.', 'sub_ms' => 'Jadual gaji mengikut jawatan, memacu kos manday/manhour pada timesheet.', 'crumb' => ['Administration', 'Position & Manday Rates']],
            'roster' => ['title' => 'Shift Roster', 'title_ms' => 'Jadual Syif', 'sub' => 'Weekly staff scheduling across branches.', 'sub_ms' => 'Penjadualan staf mingguan merentas cawangan.', 'crumb' => ['Roster']],
            'shiftswap' => ['title' => 'Shift Swaps', 'title_ms' => 'Pertukaran Syif', 'sub' => 'Request to swap or give away a roster shift — counterpart and manager approve.', 'sub_ms' => 'Mohon tukar atau serah syif — rakan dan pengurus meluluskan.', 'crumb' => ['Shift Swaps']],
            'documents' => ['title' => 'Document Vault', 'title_ms' => 'Peti Dokumen', 'sub' => 'Contracts, certificates and IDs — stored privately per employee.', 'sub_ms' => 'Kontrak, sijil dan kad pengenalan — disimpan secara peribadi bagi setiap pekerja.', 'crumb' => ['Documents']],
            'surveys' => ['title' => 'Pulse Surveys', 'title_ms' => 'Tinjauan Pulse', 'sub' => 'Short engagement and eNPS pulses — one response per person.', 'sub_ms' => 'Tinjauan penglibatan dan eNPS ringkas — satu maklum balas setiap orang.', 'crumb' => ['Surveys']],
            'ideas' => ['title' => 'Suggestion Box', 'title_ms' => 'Peti Cadangan', 'sub' => 'Share ideas and upvote the best — HR triages each through to done.', 'sub_ms' => 'Kongsi idea dan undi yang terbaik — HR menyaring setiap satu hingga selesai.', 'crumb' => ['Suggestion Box']],
            // The balance is printed live in the screen's own shelf, so the subtitle no
            // longer carries a hardcoded "12.5 days" that was true for nobody.
            'leave' => ['title' => 'My Leave', 'title_ms' => 'Cuti Saya', 'sub' => 'Apply for leave and follow your own requests. Other people\'s requests are under Approvals.', 'sub_ms' => 'Mohon cuti dan ikuti permohonan anda sendiri. Permohonan orang lain di bawah Kelulusan.', 'crumb' => ['My Work', 'My Leave']],
            'approvals-leave' => ['title' => 'Leave approvals', 'title_ms' => 'Kelulusan cuti', 'sub' => 'Leave requests from the people you verify or approve for.', 'sub_ms' => 'Permohonan cuti daripada orang yang anda sahkan atau luluskan.', 'crumb' => ['Approvals', 'Leave']],
            'approvals-claims' => ['title' => 'Claim approvals', 'title_ms' => 'Kelulusan tuntutan', 'sub' => 'Claims from the people you verify or approve for.', 'sub_ms' => 'Tuntutan daripada orang yang anda sahkan atau luluskan.', 'crumb' => ['Approvals', 'Claims']],
            'approvals-timesheet' => ['title' => 'Timesheet approvals', 'title_ms' => 'Kelulusan lembaran masa', 'sub' => 'Timesheet days from the people who report to you.', 'sub_ms' => 'Hari lembaran masa daripada orang yang melapor kepada anda.', 'crumb' => ['Approvals', 'Timesheet']],
            'calendar' => ['title' => 'Company Calendar', 'title_ms' => 'Kalendar Syarikat', 'sub' => 'Company-wide leave, holidays and events — who is out and when.', 'sub_ms' => 'Cuti, cuti umum dan acara seluruh syarikat — siapa tiada dan bila.', 'crumb' => ['Company Calendar']],
            'overtime' => ['title' => 'Overtime Requests', 'title_ms' => 'Permohonan Overtime', 'sub' => 'Log overtime hours and track approvals.', 'sub_ms' => 'Rekod jam overtime dan jejak kelulusan.', 'crumb' => ['Overtime']],
            'resignation' => ['title' => 'Resignation & Exit', 'title_ms' => 'Perletakan Jawatan & Exit', 'sub' => 'Submit a resignation, track notice and exit interviews.', 'sub_ms' => 'Hantar perletakan jawatan, jejak notis dan temu duga exit.', 'crumb' => ['Resignation']],
            'compliance' => ['title' => 'Compliance & Licenses', 'title_ms' => 'Pematuhan & Lesen', 'sub' => 'Licenses, certifications and permits with expiry alerts.', 'sub_ms' => 'Lesen, pensijilan dan permit dengan amaran tamat tempoh.', 'crumb' => ['Compliance']],
            'payroll' => ['title' => 'Payroll', 'title_ms' => 'Gaji', 'sub' => 'Monthly payroll, payslips and statutory forms.', 'sub_ms' => 'Gaji bulanan, slip gaji dan borang berkanun.', 'crumb' => ['Payroll']],
            'payroll-my' => ['title' => 'My Payroll', 'title_ms' => 'Gaji Saya', 'sub' => 'Your payslips, EA form and tax relief.', 'sub_ms' => 'Slip gaji, borang EA dan pelepasan cukai anda.', 'crumb' => ['Payroll', 'My Payroll']],
            'payroll-transaction' => ['title' => 'Transaction', 'title_ms' => 'Transaksi', 'sub' => 'Recurring and one-off pay lines, opening figures and the payroll item catalogue.', 'sub_ms' => 'Baris gaji tetap dan sekali, angka pembukaan dan katalog item gaji.', 'crumb' => ['Payroll', 'Transaction']],
            'payroll-process' => ['title' => 'Process', 'title_ms' => 'Proses', 'sub' => 'Create and track the monthly payroll run.', 'sub_ms' => 'Buat dan jejak run gaji bulanan.', 'crumb' => ['Payroll', 'Process']],
            'payroll-review' => ['title' => 'Payroll Review', 'title_ms' => 'Semakan Gaji', 'sub' => 'Check each payslip before payout, and EA forms per staff.', 'sub_ms' => 'Semak setiap slip gaji sebelum bayaran, dan borang EA setiap staf.', 'crumb' => ['Payroll', 'Payroll Review']],
            'payroll-payment' => ['title' => 'Payment', 'title_ms' => 'Pembayaran', 'sub' => 'Approve, finalize, and produce bank and statutory files.', 'sub_ms' => 'Lulus, muktamadkan, dan hasilkan fail bank dan berkanun.', 'crumb' => ['Payroll', 'Payment']],
            'payroll-form' => ['title' => 'Form', 'title_ms' => 'Borang', 'sub' => 'Statutory forms for LHDN, KWSP, PERKESO and HRDF.', 'sub_ms' => 'Borang berkanun untuk LHDN, KWSP, PERKESO dan HRDF.', 'crumb' => ['Payroll', 'Form']],
            'kpi' => ['title' => 'KPI & Performance', 'title_ms' => 'KPI & Prestasi', 'sub' => '2026 H1 cycle · mid-year review window open until 15 July.', 'sub_ms' => 'Kitaran H1 2026 · tetingkap semakan pertengahan tahun dibuka sehingga 15 Julai.', 'crumb' => ['Performance', 'KPI']],
            'achievements' => ['title' => 'Achievements & Recognition', 'title_ms' => 'Pencapaian & Pengiktirafan', 'sub' => 'Kudos, awards and milestones across the team.', 'sub_ms' => 'Pujian, anugerah dan pencapaian merentas pasukan.', 'crumb' => ['Performance', 'Achievements']],
            'reviews' => ['title' => 'Performance Reviews', 'title_ms' => 'Semakan Prestasi', 'sub' => 'Review cycles, scorecards and self-assessments.', 'sub_ms' => 'Kitaran semakan, kad skor dan penilaian kendiri.', 'crumb' => ['Performance', 'Reviews']],
            'knowledge-bank' => ['title' => 'Knowledge Bank', 'title_ms' => 'Bank Pengetahuan', 'sub' => "Share one lesson learned every month — and search the company's collective know-how.", 'sub_ms' => 'Kongsi satu pengajaran setiap bulan — dan cari himpunan pengetahuan syarikat.', 'crumb' => ['Knowledge Bank']],
            'tot' => ['title' => 'TOT Sessions', 'title_ms' => 'Sesi TOT', 'sub' => 'Transfer of Technology, first Saturday of every month. One person, one topic.', 'sub_ms' => 'Transfer of Technology, Sabtu pertama setiap bulan. Satu orang, satu topik.', 'crumb' => ['TOT Sessions']],
            'tot-roster' => ['title' => 'TOT Roster', 'title_ms' => 'Jadual TOT', 'sub' => 'Assign a presenter to each month. Click a person and the cursor moves on.', 'sub_ms' => 'Tetapkan pembentang untuk setiap bulan. Klik seseorang dan kursor bergerak ke bulan seterusnya.', 'crumb' => ['TOT Sessions', 'Roster']],
            'messages' => ['title' => 'Messages', 'title_ms' => 'Mesej', 'sub' => 'Direct one-to-one messages with your colleagues.', 'sub_ms' => 'Mesej terus satu-dengan-satu bersama rakan sekerja.', 'crumb' => ['Messages']],
            'claims' => ['title' => 'My Claims', 'title_ms' => 'Tuntutan Saya', 'sub' => 'Claim back what you spent for work. Other people\'s claims are under Approvals.', 'sub_ms' => 'Tuntut balik wang yang anda belanja untuk kerja. Tuntutan orang lain di bawah Kelulusan.', 'crumb' => ['My Work', 'My Claims']],
            'claims-approvals' => ['title' => 'Claim approvals', 'title_ms' => 'Kelulusan Tuntutan', 'sub' => 'Decide first, review the ledger second.', 'sub_ms' => 'Buat keputusan dahulu, semak lejar kemudian.', 'crumb' => ['Claims', 'Approvals']],
            'claims-all' => ['title' => 'All Claims', 'title_ms' => 'Semua Tuntutan', 'sub' => 'Every claim in the company, by payroll month.', 'sub_ms' => 'Semua tuntutan syarikat, mengikut bulan gaji.', 'crumb' => ['Claims', 'All Claims']],
            'claims-settings' => ['title' => 'Claims Settings', 'title_ms' => 'Tetapan Tuntutan', 'sub' => 'Cut-off day, medical cap and mileage rates.', 'sub_ms' => 'Hari tutup, had perubatan dan kadar mileage.', 'crumb' => ['Claims', 'Claims Settings']],
            'claim-approvals' => ['title' => 'Claim approvals', 'title_ms' => 'Kelulusan Tuntutan', 'sub' => 'Decide first, review the ledger second.', 'sub_ms' => 'Buat keputusan dahulu, semak lejar kemudian.', 'crumb' => ['Claim approvals']],
            'expenses' => ['title' => 'Expense Reports', 'title_ms' => 'Laporan Perbelanjaan', 'sub' => 'Itemised expense reports with receipts — submit a batch for approval.', 'sub_ms' => 'Laporan perbelanjaan terperinci dengan resit — hantar sekumpulan untuk kelulusan.', 'crumb' => ['Expense Reports']],
            'probation' => ['title' => 'Probation Tracking', 'title_ms' => 'Penjejakan Percubaan', 'sub' => 'New-hire probation periods, check-ins and confirmation decisions.', 'sub_ms' => 'Tempoh percubaan pekerja baharu, semakan dan keputusan pengesahan jawatan.', 'crumb' => ['Probation']],
            'helpdesk' => ['title' => 'Helpdesk', 'title_ms' => 'Helpdesk', 'sub' => 'Raise and track IT, facilities and HR support tickets.', 'sub_ms' => 'Bangkitkan dan jejak tiket sokongan IT, fasiliti dan HR.', 'crumb' => ['Helpdesk']],
            'events' => ['title' => 'Company Events', 'title_ms' => 'Acara Syarikat', 'sub' => 'Town halls, training, holidays and socials — RSVP once per event.', 'sub_ms' => 'Town hall, latihan, cuti umum dan acara sosial — RSVP sekali setiap acara.', 'crumb' => ['Events']],
            'memos' => ['title' => 'Memos', 'title_ms' => 'Memo', 'sub' => 'Memos from HR, with their documents.', 'sub_ms' => 'Memo daripada HR berserta dokumennya.', 'crumb' => ['My Work', 'Memos']],
            'office-requests' => ['title' => 'Office Requests', 'title_ms' => 'Permintaan Pejabat', 'sub' => 'Report an office issue or request an item — a shared wishlist and to-do for the Admin team.', 'sub_ms' => 'Laporkan isu pejabat atau mohon item — senarai hajat dan tugasan dikongsi untuk pasukan Admin.', 'crumb' => ['Office Requests']],
            'offboarding' => ['title' => 'Offboarding', 'title_ms' => 'Offboarding', 'sub' => 'Exit clearance and final sign-offs for departing staff.', 'sub_ms' => 'Penyelesaian exit dan pengesahan akhir bagi staf yang berhenti.', 'crumb' => ['Offboarding']],
            'goals' => ['title' => 'Goals & OKRs', 'title_ms' => 'Matlamat & OKR', 'sub' => 'Set objectives and track key-result progress.', 'sub_ms' => 'Tetapkan objektif dan jejak kemajuan key result.', 'crumb' => ['Performance', 'Goals & OKRs']],
            'recruitment' => ['title' => 'Recruitment', 'title_ms' => 'Pengambilan', 'sub' => 'Open job requisitions and track candidates through the hiring pipeline.', 'sub_ms' => 'Permohonan jawatan terbuka dan jejak calon melalui saluran pengambilan.', 'crumb' => ['Recruitment']],
            'cases' => ['title' => 'Cases', 'title_ms' => 'Kes', 'sub' => 'Confidential disciplinary and grievance case management.', 'sub_ms' => 'Pengurusan kes tatatertib dan rungutan secara sulit.', 'crumb' => ['Cases']],
            'loans' => ['title' => 'Loans & Advances', 'title_ms' => 'Pinjaman & Pendahuluan', 'sub' => 'Request a loan or salary advance and track approvals.', 'sub_ms' => 'Mohon pinjaman atau pendahuluan gaji dan jejak kelulusan.', 'crumb' => ['Loans & Advances']],
            'pettycash' => ['title' => 'Petty Cash', 'title_ms' => 'Wang Runcit', 'sub' => 'Branch cash floats, disbursements and replenishments.', 'sub_ms' => 'Peruntukan tunai cawangan, pengeluaran dan penambahan semula.', 'crumb' => ['Petty Cash']],
            'benefits' => ['title' => 'Benefits & Insurance', 'title_ms' => 'Faedah & Insurans', 'sub' => 'Review available plans and manage your enrollment.', 'sub_ms' => 'Semak pelan yang tersedia dan urus pendaftaran anda.', 'crumb' => ['Benefits']],
            'wellness' => ['title' => 'Wellness & EAP', 'title_ms' => 'Kesihatan & EAP', 'sub' => 'Confidential wellbeing check-ins and support resources.', 'sub_ms' => 'Daftar masuk kesejahteraan sulit dan sumber sokongan.', 'crumb' => ['Wellness']],
            'travel' => ['title' => 'Travel & Business Trips', 'title_ms' => 'Perjalanan & Lawatan Kerja', 'sub' => 'Request business trips and track approvals.', 'sub_ms' => 'Mohon lawatan kerja dan jejak kelulusan.', 'crumb' => ['Travel']],
            'rooms' => ['title' => 'Meeting Rooms', 'title_ms' => 'Bilik Mesyuarat', 'sub' => 'Book a room — overlapping confirmed bookings are blocked automatically.', 'sub_ms' => 'Tempah bilik — tempahan disahkan yang bertindih disekat secara automatik.', 'crumb' => ['Room Booking']],
            'vehicles' => ['title' => 'Vehicle Booking', 'title_ms' => 'Tempahan Kenderaan', 'sub' => 'Book a company vehicle — overlapping confirmed bookings are blocked automatically.', 'sub_ms' => 'Tempah kenderaan syarikat — tempahan disahkan yang bertindih disekat secara automatik.', 'crumb' => ['Vehicle Booking']],
            'assets' => ['title' => 'Asset Register', 'title_ms' => 'Daftar Aset', 'sub' => 'Company assets and who they are assigned to.', 'sub_ms' => 'Aset syarikat dan kepada siapa ia diberikan.', 'crumb' => ['Assets']],
            'shared-resources' => ['title' => 'Shared Resources', 'title_ms' => 'Sumber Bersama', 'sub' => 'Company accounts and tools everyone shares — links and logins in one place.', 'sub_ms' => 'Akaun dan alat syarikat yang dikongsi semua — pautan dan log masuk dalam satu tempat.', 'crumb' => ['Shared Resources']],
            'training' => ['title' => 'Training & Certifications', 'title_ms' => 'Latihan & Pensijilan', 'sub' => 'Assigned courses, mandatory training and completion status.', 'sub_ms' => 'Kursus ditugaskan, latihan wajib dan status penyiapan.', 'crumb' => ['Training']],
            'progression' => ['title' => 'Progression', 'title_ms' => 'Kemajuan Kerjaya', 'sub' => 'Confirm, update, resign or rehire a staff member. Every change lands on their timeline.', 'sub_ms' => 'Sahkan, kemas kini, berhenti atau ambil semula pekerja. Setiap perubahan direkod pada garis masa mereka.', 'crumb' => ['Company', 'Progression']],
            'orgchart' => ['title' => 'Organisation Chart', 'title_ms' => 'Carta Organisasi', 'sub' => 'Reporting lines across the company.', 'sub_ms' => 'Garis pelaporan merentas syarikat.', 'crumb' => ['Company', 'Organisation Chart']],
            'profile-test' => ['title' => 'My Profile Test', 'title_ms' => 'Ujian Profil Saya', 'sub' => 'A short working-style check — no right or wrong answers. Your result shows on your profile.', 'sub_ms' => 'Semakan gaya kerja ringkas — tiada jawapan betul atau salah. Keputusan anda dipaparkan pada profil anda.', 'crumb' => ['Company', 'My Profile Test']],
            'profile-test-results' => ['title' => 'Profile Test Results', 'title_ms' => 'Keputusan Ujian Profil', 'sub' => 'Everyone\'s answers, read-only. Managers see their own staff.', 'sub_ms' => 'Jawapan semua orang, baca sahaja. Pengurus melihat staf sendiri.', 'crumb' => ['Reports', 'Profile Test Results']],
            'profile-test-admin' => ['title' => 'Profile Test Editor', 'title_ms' => 'Editor Ujian Profil', 'sub' => 'Manage the working-style and colour questions everyone answers.', 'sub_ms' => 'Urus soalan gaya kerja dan colour yang dijawab oleh semua orang.', 'crumb' => ['Administration', 'Profile Test Editor']],
            'timesheet-setup' => ['title' => 'Timesheet Setup', 'title_ms' => 'Tetapan Lembaran Masa', 'sub' => 'The categories staff pick when allocating their week.', 'sub_ms' => 'Kategori yang dipilih staf semasa memperuntukkan minggu mereka.', 'crumb' => ['Administration', 'Timesheet Setup']],
            'projects' => ['title' => 'Projects', 'title_ms' => 'Projek', 'sub' => 'Every project in Unijaya, and the sub-pillars they all share.', 'sub_ms' => 'Setiap projek di Unijaya, dan sub-tiang yang dikongsi semuanya.', 'crumb' => ['Projects']],
            // Retired slug, same destination — see AppController::screen.
            'project-quick-create' => ['title' => 'Projects', 'title_ms' => 'Projek', 'sub' => 'Every project in Unijaya, and the sub-pillars they all share.', 'sub_ms' => 'Setiap projek di Unijaya, dan sub-tiang yang dikongsi semuanya.', 'crumb' => ['Projects']],
            'timesheet-reports' => ['title' => 'Timesheet Reports', 'title_ms' => 'Laporan Lembaran Masa', 'sub' => 'Staff time allocation by project and by person over a period.', 'sub_ms' => 'Peruntukan masa staf mengikut projek dan mengikut individu untuk satu tempoh.', 'crumb' => ['Reports', 'Timesheet Reports']],
            'reports' => ['title' => 'Workforce Reports', 'title_ms' => 'Laporan Tenaga Kerja', 'sub' => 'Workforce, capacity and leave summaries.', 'sub_ms' => 'Ringkasan tenaga kerja, kapasiti dan cuti.', 'crumb' => ['Reports', 'Workforce Reports']],
            'handbook' => ['title' => 'Employee Handbook', 'title_ms' => 'Buku Panduan Pekerja', 'sub' => 'Company policies, SOPs and required acknowledgements.', 'sub_ms' => 'Polisi syarikat, SOP dan pengakuan yang diperlukan.', 'crumb' => ['Handbook']],
            'awards' => ['title' => 'Awards', 'title_ms' => 'Anugerah', 'sub' => "This month's winners, nominations and past winners.", 'sub_ms' => 'Pemenang bulan ini, pencalonan dan pemenang terdahulu.', 'crumb' => ['Awards']],
            'wins' => ['title' => 'Wins', 'title_ms' => 'Kejayaan', 'sub' => 'Every Big Deal Alert ever raised, newest first.', 'sub_ms' => 'Setiap Big Deal Alert yang pernah diajukan, terkini dahulu.', 'crumb' => ['Wins']],
            'wrapped' => ['title' => 'Wrapped', 'title_ms' => 'Wrapped', 'sub' => 'Your month, story-card style. Numbers and dates only.', 'sub_ms' => 'Bulan anda, gaya kad cerita. Nombor dan tarikh sahaja.', 'crumb' => ['The Playground', 'Wrapped']],
            'plot-twist' => ['title' => "This Week's Plot Twist", 'title_ms' => 'Plot Twist Minggu Ini', 'sub' => 'One fun company poll a week. Anonymous — nobody sees who picked what.', 'sub_ms' => 'Satu tinjauan syarikat yang seronok setiap minggu. Tanpa nama — tiada siapa nampak siapa memilih apa.', 'crumb' => ['The Playground', 'Plot Twist']],
            'side-quests' => ['title' => 'Side Quests', 'title_ms' => 'Side Quests', 'sub' => 'Small optional challenges with nothing to do with KPI. Finish one, post it, wear the badge.', 'sub_ms' => 'Cabaran pilihan kecil yang tiada kaitan dengan KPI. Selesaikan satu, pos, dan pakai lencana.', 'crumb' => ['The Playground', 'Side Quests']],
            'setup' => ['title' => 'Setup Wizard', 'title_ms' => 'Bestari Persediaan', 'sub' => 'Get your company workspace ready, step by step.', 'sub_ms' => 'Sediakan ruang kerja syarikat anda, langkah demi langkah.', 'crumb' => ['Administration', 'Setup Wizard']],
            'staff-load' => ['title' => 'Add & Import Staff', 'title_ms' => 'Tambah & Import Staf', 'sub' => 'Add employees one at a time, bulk-import from a CSV, and provision their logins.', 'sub_ms' => 'Tambah pekerja seorang demi seorang, import pukal daripada CSV, dan sediakan login mereka.', 'crumb' => ['Administration', 'Add & Import Staff']],
            'settings' => ['title' => 'Company Settings', 'title_ms' => 'Tetapan Syarikat', 'sub' => 'Workspace profile, statutory numbers, branches and departments.', 'sub_ms' => 'Profil ruang kerja, nombor berkanun, cawangan dan jabatan.', 'crumb' => ['Administration', 'Company Settings']],
            'roles' => ['title' => 'Roles & Permissions', 'title_ms' => 'Peranan & Kebenaran', 'sub' => 'Assign access roles to workspace members.', 'sub_ms' => 'Tetapkan peranan akses kepada ahli ruang kerja.', 'crumb' => ['Administration', 'Roles & Permissions']],
            'audit' => ['title' => 'Audit Logs', 'title_ms' => 'Log Audit', 'sub' => 'Recent administrative and approval activity.', 'sub_ms' => 'Aktiviti pentadbiran dan kelulusan terkini.', 'crumb' => ['Reports', 'Audit Logs']],
            'oversight' => ['title' => 'Oversight', 'title_ms' => 'Pengawasan', 'sub' => 'Workforce, attendance, leave, timesheet and audit reports, in one place.', 'sub_ms' => 'Laporan tenaga kerja, kehadiran, cuti, lembaran masa dan audit, di satu tempat.', 'crumb' => ['Reports', 'Oversight']],
            'security' => ['title' => 'My settings', 'title_ms' => 'Tetapan saya', 'sub' => 'Your account, sign-in security, background and AI access. Only you see these.', 'sub_ms' => 'Akaun, keselamatan log masuk, latar belakang dan akses AI anda. Hanya anda yang melihatnya.', 'crumb' => ['Account', 'My settings']],
            'soon' => ['title' => 'Module', 'title_ms' => 'Modul', 'sub' => 'This module is part of the AmanahKu platform.', 'sub_ms' => 'Modul ini sebahagian daripada platform AmanahKu.', 'crumb' => ['Module']],
        ];

        return $pages[$screen] ?? $pages['soon'];
    }

    /**
     * Bahasa Melayu translations for breadcrumb segments. Keys are the exact
     * English crumb strings used in page() and the profile/dash overrides.
     * Segments not present here (tenant names, employee names) fall through
     * to the English original, which is correct — proper nouns are not translated.
     */
    public static function crumbMap(): array
    {
        return [
            'Dashboard' => 'Papan Pemuka',
            'People' => 'Warga Kerja',
            'Employees' => 'Pekerja',
            'Employee Profile' => 'Profil Pekerja',
            'My Profile Test' => 'Ujian Profil Saya',
            'Profile Test Editor' => 'Editor Ujian Profil',
            'Attendance Reports' => 'Laporan Kehadiran',
            'Timesheet Setup' => 'Tetapan Lembaran Masa',
            'Timesheet Reports' => 'Laporan Lembaran Masa',
            'Organisation Chart' => 'Carta Organisasi',
            'My Work' => 'Kerja Saya',
            'Board' => 'Papan Kerja',
            'Timesheets' => 'Lembaran Masa',
            'Learning Library' => 'Pustaka Pembelajaran',
            'Performance' => 'Prestasi',
            'Skills Matrix' => 'Matriks Kemahiran',
            'Referrals' => 'Rujukan',
            'AI Workforce Intelligence' => 'Risikan Tenaga Kerja AI',
            'Attendance' => 'Kehadiran',
            'Position & Manday Rates' => 'Jawatan & Kadar Manday',
            'Roster' => 'Jadual Syif',
            'Shift Swaps' => 'Pertukaran Syif',
            'Documents' => 'Dokumen',
            'Surveys' => 'Tinjauan',
            'Suggestion Box' => 'Peti Cadangan',
            'Leave' => 'Cuti',
            'New Application' => 'Permohonan Baharu',
            'Company Calendar' => 'Kalendar Syarikat',
            'Overtime' => 'Kerja Lebih Masa',
            'Resignation' => 'Perletakan Jawatan',
            'Compliance' => 'Pematuhan',
            'Payroll' => 'Gaji',
            'KPI' => 'KPI',
            'Achievements' => 'Pencapaian',
            'Reviews' => 'Semakan',
            'Onboarding' => 'Onboarding',
            'Knowledge Bank' => 'Bank Pengetahuan',
            'Messages' => 'Mesej',
            'Claims' => 'Tuntutan',
            'Claim approvals' => 'Kelulusan Tuntutan',
            'Expense Reports' => 'Laporan Perbelanjaan',
            'Probation' => 'Percubaan',
            'Helpdesk' => 'Helpdesk',
            'Events' => 'Acara',
            'Offboarding' => 'Offboarding',
            'Goals & OKRs' => 'Matlamat & OKR',
            'Recruitment' => 'Pengambilan',
            'Cases' => 'Kes',
            'Loans & Advances' => 'Pinjaman & Pendahuluan',
            'Petty Cash' => 'Wang Runcit',
            'Benefits' => 'Faedah',
            'Wellness' => 'Kesihatan',
            'Travel' => 'Perjalanan',
            'Room Booking' => 'Tempahan Bilik',
            'Vehicle Booking' => 'Tempahan Kenderaan',
            'Assets' => 'Aset',
            'Shared Resources' => 'Sumber Bersama',
            'Training' => 'Latihan',
            'Reports' => 'Laporan',
            'Approvals' => 'Kelulusan',
            'My Work' => 'Kerja Saya',
            'Company' => 'Syarikat',
            'My Leave' => 'Cuti Saya',
            'My Claims' => 'Tuntutan Saya',
            'My settings' => 'Tetapan saya',
            'Handbook' => 'Buku Panduan',
            'Administration' => 'Pentadbiran',
            'Company Settings' => 'Tetapan Syarikat',
            'Roles & Permissions' => 'Peranan & Kebenaran',
            'Reports & Audit' => 'Laporan & Audit',
            'Audit Logs' => 'Log Audit',
            'Account' => 'Akaun',
            'Security' => 'Keselamatan',
            'Module' => 'Modul',
        ];
    }

    /** Translate a single breadcrumb segment to BM, falling back to the original. */
    public static function crumbMs(string $segment): string
    {
        return self::crumbMap()[$segment] ?? $segment;
    }

    /**
     * Render user-entered text safe for the page, with GitHub-flavored markdown
     * (bold/italic/headings/lists/links) and bare URLs turned into clickable
     * links. Raw HTML in the input is escaped, not executed, and links can't
     * carry unsafe schemes like javascript: — same config as ticket/timesheet
     * descriptions (see .uj-markdown usages). Output is meant for {!! !!}.
     */
    public static function linkify(string $text): string
    {
        return Str::markdown($text, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
    }

    /**
     * Dashboard title/subtitle override per persona.
     *
     * The management & hr subtitles carry LIVE workforce figures supplied via $stats
     * (see AppController::dashStats) — never the old hardcoded "186" seed. employee &
     * manager subtitles remain canned demo copy this phase.
     */
    public static function dashHeading(string $persona, array $stats = [], ?Employee $employee = null): array
    {
        $headcount = (int) ($stats['headcount'] ?? 0);
        $onProbation = (int) ($stats['on_probation'] ?? 0);
        $company = $stats['company'] ?? 'Unijaya Resources';

        $employees = $headcount.' '.Str::plural('employee', $headcount);

        // The confirmations clause is Probation-module data (see dashStats). The key is
        // absent when that module is off, and the sentence is built from the clauses that
        // are actually present, so no dangling "· 0 confirmations due this month" is left.
        $hrClauses = ["{$headcount} headcount", "{$onProbation} on probation"];
        $hrClausesMs = ["{$headcount} jumlah pekerja", "{$onProbation} dalam percubaan"];

        if (isset($stats['confirmations_due'])) {
            $due = (int) $stats['confirmations_due'];
            $hrClauses[] = $due.' '.Str::plural('confirmation', $due).' due this month';
            $hrClausesMs[] = "{$due} pengesahan jawatan perlu diputuskan bulan ini";
        }

        // Manager subtitle is driven by the viewer's real reporting line (see
        // BuildsDashboardData::managerHeadingStats), replacing the old fixed "8 direct reports" copy.
        $directReports = (int) ($stats['direct_reports'] ?? 0);
        $onLeave = (int) ($stats['on_leave'] ?? 0);
        $outstanding = (int) ($stats['timesheets_outstanding'] ?? 0);
        $reportsLabel = $directReports.' '.Str::plural('direct report', $directReports);
        $timesheetsLabel = $outstanding.' '.Str::plural('timesheet', $outstanding);

        return [
            'employee' => self::employeeHeading($employee),
            'manager' => ['title' => 'Team Overview — People & Culture', 'title_ms' => 'Gambaran Pasukan — People & Culture', 'sub' => "{$reportsLabel} · {$onLeave} on leave · {$timesheetsLabel} outstanding.", 'sub_ms' => "{$directReports} laporan terus · {$onLeave} bercuti · {$outstanding} lembaran masa belum dihantar."],
            'management' => ($stats['ai_insights'] ?? true)
                ? ['title' => 'Workforce Intelligence', 'title_ms' => 'Workforce Intelligence', 'sub' => "{$company} · {$employees} · live capacity & risk view.", 'sub_ms' => "{$company} · {$headcount} pekerja · paparan kapasiti & risiko secara langsung."]
                : ['title' => 'Management Overview', 'title_ms' => 'Gambaran Pengurusan', 'sub' => "{$company} · {$employees}.", 'sub_ms' => "{$company} · {$headcount} pekerja."],
            'hr' => ['title' => 'HR Operations', 'title_ms' => 'Operasi HR', 'sub' => implode(' · ', $hrClauses).'.', 'sub_ms' => implode(' · ', $hrClausesMs).'.'],
        ][$persona] ?? ['title' => 'Dashboard', 'sub' => ''];
    }

    /**
     * Personal dashboard heading for the employee persona — a time-of-day greeting,
     * the viewer's own first name, and today's date. The server clock runs on
     * Asia/Kuala_Lumpur (config/app.php), so one timezone drives the greeting for
     * every staff member. Both language strings are returned; the blade x-text
     * ternary picks EN or BM at render, matching the rest of the app.
     */
    private static function employeeHeading(?Employee $employee): array
    {
        $hour = (int) now()->hour;

        // English keeps the familiar three-way split; Malay is more granular
        // (pagi / tengah hari / petang / malam) so it reads naturally to local staff.
        // Pre-dawn (0–4) reads as night, not morning — night-shift staff clock in then.
        [$greetEn, $greetMs] = match (true) {
            $hour < 5 => ['Good evening', 'Selamat malam'],
            $hour < 12 => ['Good morning', 'Selamat pagi'],
            $hour < 14 => ['Good afternoon', 'Selamat tengah hari'],
            $hour < 19 => ['Good afternoon', 'Selamat petang'],
            default => ['Good evening', 'Selamat malam'],
        };

        // First name only — the first whitespace-delimited token works for both
        // "Aisyah Rahman" → "Aisyah" and "Nabil Syafiq Bin Azlan" → "Nabil".
        $name = trim((string) ($employee->name ?? ''));
        $firstName = $name === '' ? '' : (string) Str::of($name)->squish()->explode(' ')->first();

        $titleEn = $firstName === '' ? $greetEn : "{$greetEn}, {$firstName}";
        $titleMs = $firstName === '' ? $greetMs : "{$greetMs}, {$firstName}";

        return [
            'title' => $titleEn,
            'title_ms' => $titleMs,
            'sub' => self::todayLabel('en')." · here's what needs your attention today.",
            'sub_ms' => self::todayLabel('ms').' · ini perkara yang perlu perhatian anda hari ini.',
        ];
    }

    /** Today's date: "Tuesday, 7 July 2026" (en) / "Selasa, 7 Julai 2026" (ms). */
    private static function todayLabel(string $lang): string
    {
        $now = now();
        if ($lang === 'en') {
            return $now->format('l, j F Y');
        }
        // Carbon ships no bundled BM locale here, so map by hand (mirrors
        // KnowledgeController::monthLabels and timesheet-capture.js day names).
        $days = ['Ahad', 'Isnin', 'Selasa', 'Rabu', 'Khamis', 'Jumaat', 'Sabtu'];
        $months = [1 => 'Januari', 'Februari', 'Mac', 'April', 'Mei', 'Jun', 'Julai', 'Ogos', 'September', 'Oktober', 'November', 'Disember'];

        return $days[$now->dayOfWeek].', '.$now->day.' '.$months[(int) $now->month].' '.$now->year;
    }

    /** Management operational risk feed (canned this phase). */
    public static function operationalRisks(): array
    {
        return [
            ['t' => 'Operations at 96% capacity for 3rd consecutive week', 'sev' => 'High', 'sevc' => 'red'],
            ['t' => '12 timesheets missing across 3 departments', 'sev' => 'Medium', 'sevc' => 'amber'],
            ['t' => 'Logistics: 5 assignments overdue, 2 critical', 'sev' => 'High', 'sevc' => 'red'],
            ['t' => '3 certifications expiring within 30 days', 'sev' => 'Low', 'sevc' => 'amber'],
        ];
    }

    /** AI assistant seed conversation for the current screen/persona. */
    public static function aiMessages(string $persona, string $screen): array
    {
        if ($persona === 'manager' || $screen === 'workload') {
            return [
                ['isAi' => true, 'text' => 'Your team is at 84% capacity this week. Faizal Othman is overloaded (red): 47 assigned hours against a 40h capacity, plus 3 adhoc items.'],
                ['isAi' => true, 'text' => 'I recommend moving the "Q3 vendor audit" assignment from Faizal to Nurul Iman, who is at 61% utilisation. Shall I draft the reassignment for your approval?', 'source' => 'Workload model · live data'],
            ];
        }

        return [
            ['isAi' => true, 'text' => 'Good morning Aisyah. You have 2 assignments due this week and your timesheet is not yet submitted. Want me to draft it from your recorded tasks?'],
        ];
    }

    public static function aiPrompts(): array
    {
        return [
            'Who on my team is overloaded this week?',
            'Summarise overdue assignments',
            'Draft my timesheet from my tasks',
        ];
    }
}
