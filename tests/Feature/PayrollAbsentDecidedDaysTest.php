<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PayrollItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Process Payroll Review: a decided absent day looks finished (SPEC-20261229-decided-days). It has no box, only its pill and
 * Change; Select all and its count reach only undecided days and days opened with Change, so a bulk action never
 * overwrites an earlier decision.
 */
class PayrollAbsentDecidedDaysTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_review_list_and_popup_show_a_decided_day_without_a_box_and_a_plain_state(): void
    {
        $tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        PayrollItem::seedFor($tenant);
        $hr = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('password')]);
        $hr->tenants()->attach($tenant->id, ['role' => 'hr']);

        $html = $this->actingAs($hr)->withSession(['current_tenant' => $tenant->id])
            ->get(route('app.screen', ['screen' => 'payroll-process']))->assertOk()->getContent();

        // The box only renders for an open day; a decided one gets Change instead: the calendar (open and done people) and the popup.
        $this->assertSame(3, substr_count($html, '<template x-if="absentIsOpen(p, d)">'."\n".'        <label class="pw-cal-day" data-day'));
        $this->assertSame(1, substr_count($html, '<template x-if="absentIsOpen(popupPerson(), d)"><input type="checkbox"'));
        $this->assertStringContainsString("t('Change', 'Ubah')", $html);
        $this->assertStringContainsString("'Ubah keputusan untuk ' + absentDay(d.date)", $html);
        // Enter presses every ordinary button through the form's guard, so Change needs no Enter handler of its own.
        $this->assertStringContainsString('@keydown.enter="enterGuard($event)"', $html);
        $this->assertStringNotContainsString('@keydown.enter.prevent.stop="absentChange', $html);
        // A day shows a leave note only when there is a request: no "Not decided" or "No request" on each day any more.
        $this->assertStringContainsString('<span x-show="absentDayNote(popupPerson(), d)" class="pw-absent-note"', $html);
        // The calendar: loaded when the row opens, Mon to Sun weeks, a whole-cell tick with Enter as well as Space, a spoken name per
        // day, quiet days with words reachable by focus or tap, and a legend in the cells' own looks.
        $this->assertStringContainsString('x-effect="absentExpanded(p) && absentCalLoad(p)"', $html);
        $this->assertStringContainsString('x-for="(week, wi) in absentWeeks()"', $html);
        $this->assertStringContainsString('@keydown.enter.prevent.stop="absentOn[absentKey(p, d)] = ! absentOn[absentKey(p, d)]"', $html);
        $this->assertStringContainsString(':aria-label="absentDayName(p, d)"', $html);
        $this->assertStringContainsString(':tabindex="absentQuietWord(p, date) ? 0 : null"', $html);
        $this->assertStringContainsString('<i class="pw-cal-key" data-k="paid">✓</i>', $html);
        // Report lenses: quiet counts on the closed row, one legend for the list with only the keys that occur, marks in amber.
        $this->assertStringContainsString('x-text="absentLensWords(p)"', $html);
        $this->assertSame(1, substr_count($html, 'class="pw-cal-legend"'));
        $this->assertStringContainsString('<span x-show="absentLegend().includes(\'late\')"><i class="pw-cal-key" data-k="late">45m</i>', $html);
        $this->assertStringContainsString('<span x-show="absentLegend().includes(\'miss\')"><i class="pw-cal-key" data-k="late">⊘</i>', $html);
        $this->assertStringNotContainsString('Tanda jingga', $html);
        // One list instead of five tabs (SPEC-20261229-decided-days 26, 27): the filter menu has the lenses, people without a day to
        // decide sit under "For reference", closed, and the report link stays.
        $this->assertStringNotContainsString('role="tablist"', $html);
        $this->assertStringContainsString("['undecided', 'To decide', 'Perlu diputuskan'], ['late', 'Late', 'Lewat'], ['short', 'Short hours', 'Kurang jam'], ['miss', 'No clock-out', 'Tiada clock-out'], ['remark', 'With remark', 'Ada catatan']", $html);
        $this->assertStringContainsString("t('For reference', 'Untuk rujukan') + ' (' + absentRefPeople().length + ')'", $html);
        $this->assertStringContainsString('<template x-if="absentShowRef">', $html);
        $this->assertStringContainsString(':href="attReportUrl()"', $html);
        // Nothing at 0: Select all for everyone and the paid / unpaid counts.
        $this->assertStringContainsString('<label x-show="absentTickCount(absentEveryone())" class="pw-absent-all">', $html);
        $this->assertStringContainsString('<span x-show="absentCountOf(p, \'paid\')">', $html);
        $this->assertStringContainsString("t('Select all days to decide', 'Pilih semua hari belum diputuskan')", $html);
        $this->assertStringNotContainsString('absentLeaveLabel(p, d)"></span>', $html);
        // One heading line with the bar, and the Process button says what is left.
        $this->assertStringContainsString("reviewProgress().decided + ' daripada ' + reviewProgress().total + ' diputuskan'", $html);
        $this->assertStringContainsString("t('Saved automatically', 'Disimpan automatik')", $html);
        $this->assertStringContainsString("'Tinggal ' + \$store.absentGate?.left + ' hari belum diputuskan'", $html);
        $this->assertStringContainsString("t('Not saved: ', 'Tidak disimpan: ') + bar.error", $html);
        // One short row per person ("3 hari belum" or ✓ Selesai), opened on click; finished people fold into "Selesai (N)".
        $this->assertStringContainsString(':aria-expanded="absentExpanded(p)"', $html);
        $this->assertStringContainsString("absentOpenDays(p).length + ' hari belum'", $html);
        $this->assertStringContainsString("'✓ ' + t('Done', 'Selesai') + ' (' + absentShown().filter(x => absentDone(x)).length + ')'", $html);
        $this->assertStringContainsString(":aria-label=\"t('See leave for ', 'Lihat cuti ') + p.name\"", $html);
        // One filter menu in place of the chips; Select all for everyone, per person and in the popup, with their counts.
        $this->assertStringContainsString('<select x-model="absentFilter"', $html);
        $this->assertStringNotContainsString('class="pw-fbtn" style="width:auto;height:32px;', $html);
        $this->assertStringContainsString("t('Select all for everyone', 'Pilih semua untuk semua orang') + ' (' + absentTickCount(absentEveryone()) + ')'", $html);
        $this->assertStringContainsString('absentTickAll([popupPerson()], $event.target.checked, p => absentOpenDays(p))', $html);
        $this->assertStringContainsString('@click="absentCancel()"', $html);
        // The two notices above fold to one line with See.
        $this->assertStringContainsString('@click="openOutside = ! openOutside"', $html);
        $this->assertStringContainsString('@click="openPcb = ! openPcb"', $html);
        // Save and continue: per company and user in this browser; Continue on step 1.
        $this->assertStringContainsString('amanahku-payroll-review:'.$tenant->id.':'.$hr->id, $html);
        // A month with a Month End run is processed: the wizard gets the list and drops that month's saved review.
        $this->assertStringContainsString('monthlyRunPeriods\\u0022:[]', $html);
        $this->assertStringContainsString("'Sambung semakan ' + reviewMonth(v.period) + ' (' + v.decided + ' daripada ' + v.total + ' hari)'", $html);
    }

    /** Runs the real absentLeave() script in node: Select all, Change, Cancel and save on a mix of decided and open days. */
    public function test_select_all_never_reaches_a_decided_day_unless_it_was_opened_with_change(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed on this runner.');
        }
        preg_match('/<script>(.*?)<\/script>/s', file_get_contents(resource_path('views/partials/payroll/process/absent-leave-popup.blade.php')), $m);

        $js = $m[1].<<<'JS'
            globalThis.document = { querySelectorAll: () => [] };
            const s = Object.assign(absentLeave('', '', '', ''), {
                absentOn: {}, absentFor: 'k', step: 3, $nextTick: f => f(),
                absent: { loading: false, people: [
                    { id: 1, days: [{ date: 'a' }, { date: 'b' }, { date: 'c', pending: true }], decisions: { a: { decision: 'paid', remark: 'x' } } },
                    { id: 2, days: [{ date: 'a' }], decisions: { a: { decision: 'unpaid' } } },
                    { id: 3, no_clock: true, days: [{ date: 'a' }], decisions: {} },
                ] },
                absentKey: (p, d) => p.id + '|' + d.date, absentPeople() { return this.absent.people; }, absentWanted: () => true, t: en => en,
            });
            const [p1, p2, p3] = s.absent.people, ticked = () => Object.keys(s.absentOn).filter(k => s.absentOn[k]).sort();
            const out = {};
            out.expanded = s.absent.people.map(p => s.absentExpanded(p));
            out.notes = [s.absentDayNote(p1, p1.days[0]), s.absentDayNote(p1, p1.days[1])];
            out.everyone = s.absentEveryone().map(p => p.id);
            out.count = s.absentTickCount(s.absentEveryone());
            s.absentTickAll(s.absentEveryone(), true);
            out.afterAll = ticked();
            out.allOn = s.absentAllOn(s.absentEveryone());
            out.done = [s.absentDone(p1), s.absentDone(p2), s.absentDone(p3)];
            s.absentOn['2|a'] = true; // a stale tick on a decided day is never chosen
            out.chosen = s.absentChosen().map(c => c.p.id + '|' + c.d.date).sort();
            s.absentChange(p2, p2.days[0], { closest: () => null });
            out.afterChange = [s.absentIsOpen(p2, p2.days[0]), s.absentDone(p2), s.absentChosen().length, s.absentEveryone().map(p => p.id)];
            s.absentCancel();
            out.afterCancel = [ticked(), s.absentIsOpen(p2, p2.days[0]), Object.keys(s.absentReopen).length];
            s.absentChange(p1, p1.days[0], { closest: () => null });
            out.popupOpen = s.absentOpenDays(p1).map(d => d.date);
            console.log(JSON.stringify(out));
            JS;

        $result = Process::run(['node', '-e', $js]);
        $this->assertTrue($result->successful(), $result->errorOutput());
        $out = json_decode($result->output(), true);

        // Person 2 is fully decided, person 3 has no clock in at all: only person 1's two open days (b, and c waiting) are reached.
        // Only the first unfinished person is open at first; a day's note is its Paid remark, and nothing when there is none.
        $this->assertSame([true, false, false], $out['expanded']);
        $this->assertSame(['x', ''], $out['notes']);
        $this->assertSame([1], $out['everyone']);
        $this->assertSame(2, $out['count']);
        $this->assertSame(['1|b', '1|c'], $out['afterAll']);
        $this->assertTrue($out['allOn']);
        $this->assertSame([false, true, false], $out['done']);
        $this->assertSame(['1|b', '1|c'], $out['chosen']);
        // Change opens the day ticked, so it joins the chosen days and Select all; the person is no longer Done.
        $this->assertSame([true, false, 3, [1, 2]], $out['afterChange']);
        // Cancel unticks everything chosen and closes the reopened day on its old decision.
        $this->assertSame([[], false, 0], $out['afterCancel']);
        $this->assertSame(['a', 'b', 'c'], $out['popupOpen']);
    }

    /** The real absentDecide() in node: a day opened with Change posts the flag and what HR saw; a skipped day shows its real decision and the line. */
    public function test_change_posts_what_hr_saw_and_a_skipped_day_shows_its_real_decision(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed on this runner.');
        }
        preg_match('/<script>(.*?)<\/script>/s', file_get_contents(resource_path('views/partials/payroll/process/absent-leave-popup.blade.php')), $m);

        $js = $m[1].<<<'JS'
            let posted = null;
            globalThis.document = { querySelector: () => ({ content: 'tok' }), querySelectorAll: () => [] };
            globalThis.fetch = (url, o) => { posted = JSON.parse(o.body); return Promise.resolve({ ok: true, json: () => Promise.resolve({
                decisions: { 1: { a: { decision: 'unpaid', remark: null }, b: { decision: 'unpaid', remark: null } } },
                skipped: [{ employee_id: 1, date: 'c', decision: 'paid', remark: 'other' }] }) }); };
            const s = Object.assign(absentLeave('', '/decide', '', ''), {
                absentOn: {}, absentFor: 'k', step: 3, period: '2026-12', $nextTick: f => f(),
                absent: { loading: false, people: [
                    { id: 1, days: [{ date: 'a' }, { date: 'b' }, { date: 'c' }], decisions: { a: { decision: 'paid', remark: 'x' } } },
                ] },
                absentKey: (p, d) => p.id + '|' + d.date, absentPeople() { return this.absent.people; }, absentWanted: () => true, t: (en, ms) => ms,
            });
            const p1 = s.absent.people[0];
            s.absentChange(p1, p1.days[0], { closest: () => null });
            s.absentOn['1|b'] = true; s.absentOn['1|c'] = true;
            s.absentDecide('unpaid');
            setTimeout(() => {
                console.log(JSON.stringify({ posted: posted.days, decisions: p1.decisions, skipped: s.absentSkipped, open: s.absentOpenDays(p1).length }));
            }, 10);
            JS;

        $result = Process::run(['node', '-e', $js]);
        $this->assertTrue($result->successful(), $result->errorOutput());
        $out = json_decode($result->output(), true);

        $this->assertSame([
            ['employee_id' => 1, 'date' => 'a', 'change' => true, 'seen' => ['decision' => 'paid', 'remark' => 'x']],
            ['employee_id' => 1, 'date' => 'b'],
            ['employee_id' => 1, 'date' => 'c'],
        ], $out['posted']);
        // c was skipped: it shows the decision someone else saved, not undecided and not ours.
        $this->assertSame(['decision' => 'paid', 'remark' => 'other'], $out['decisions']['c']);
        $this->assertSame('unpaid', $out['decisions']['a']['decision']);
        $this->assertSame(1, $out['skipped']);
        $this->assertSame(0, $out['open']);
    }

    /** The calendar helpers in node: Monday-first weeks, the spoken name of a day, quiet words, the chosen day and the summary. */
    public function test_the_calendar_lays_out_the_month_and_names_each_day(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed on this runner.');
        }
        preg_match('/<script>(.*?)<\/script>/s', file_get_contents(resource_path('views/partials/payroll/process/absent-leave-popup.blade.php')), $m);

        $js = $m[1].<<<'JS'
            globalThis.document = { querySelectorAll: () => [] };
            const s = Object.assign(absentLeave('', '', '', ''), {
                absentOn: {}, absentFor: 'k', step: 3, period: '2026-12', $nextTick: f => f(), $store: { ui: { lang: 'ms' } },
                absent: { loading: false, people: [
                    { id: 1, days: [{ date: '2026-12-08' }, { date: '2026-12-09' }, { date: '2026-12-10' }],
                      decisions: { '2026-12-09': { decision: 'paid', remark: 'Terlupa clock in' }, '2026-12-10': { decision: 'paid', remark: 'Terlupa clock in' } },
                      leave: { '2026-12-08': { status: 'waiting', type: { en: 'Annual', ms: 'Tahunan' } } } },
                ] },
                absentKey: (p, d) => p.id + '|' + d.date, absentPeople() { return this.absent.people; }, absentWanted: () => true, t: (en, ms) => ms,
            });
            const p = s.absent.people[0];
            s.absentCal[1] = { loading: false, error: false, days: { '2026-12-02': { s: 'late', k: ['late', 'remark'], m: 45, in: '09:45', note: 'Hantar anak' }, '2026-12-03': { s: 'late', k: ['late'], m: 185, in: '12:05', note: null },
                '2026-12-04': { s: 'late', k: ['late', 'short', 'remark'], m: null, in: '09:37', h: 6.5, note: null, note_out: 'Klinik' }, '2026-12-07': { s: 'miss', k: ['miss'], in: '09:00' }, '2026-12-01': { s: 'ontime' }, '2026-12-25': { s: 'holiday', t: 'Hari Krismas' }, '2026-12-05': { s: 'off' }, '2026-12-17': { s: 'leave', t: 'Annual Leave' } } };
            const weeks = s.absentWeeks();
            s.absentPick[1] = '2026-12-09';
            console.log(JSON.stringify({
                weeks: weeks.length, first: weeks[0], last: weeks[weeks.length - 1],
                name: s.absentDayName(p, p.days[0]), paidName: s.absentDayName(p, p.days[1]),
                words: ['2026-12-01', '2026-12-25', '2026-12-05', '2026-12-17'].map(d => s.absentQuietWord(p, d)),
                syms: ['2026-12-01', '2026-12-25', '2026-12-17'].map(d => s.absentQuietSym(p, d)),
                holiday: s.absentQuietText(p, '2026-12-25'), cell: s.absentCellWord(p, p.days[0]),
                late: [s.absentQuietWord(p, '2026-12-02'), s.absentQuietSym(p, '2026-12-03'), s.absentQuietText(p, '2026-12-02')],
                three: [s.absentQuietWord(p, '2026-12-04'), s.absentQuietText(p, '2026-12-04')], miss: [s.absentQuietSym(p, '2026-12-07'), s.absentQuietText(p, '2026-12-07')],
                legend: s.absentLegend().sort(),
                picked: s.absentPicked(p)?.date, unpaid: s.absentCountOf(p, 'unpaid'), paid: s.absentCountOf(p, 'paid'), remarks: s.absentRemarks(p),
            }));
            JS;

        $result = Process::run(['node', '-e', $js]);
        $this->assertTrue($result->successful(), $result->errorOutput());
        $out = json_decode($result->output(), true);

        // December 2026 starts on a Tuesday: five Monday-first weeks, blanks before the 1st and after the 31st.
        $this->assertSame(5, $out['weeks']);
        $this->assertSame([null, '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06'], $out['first']);
        $this->assertSame(['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', null, null, null], $out['last']);
        $this->assertSame('Selasa 8 Disember, belum diputuskan, Tahunan menunggu', $out['name']);
        $this->assertSame('Rabu 9 Disember, Bergaji: Terlupa clock in', $out['paidName']);
        $this->assertSame(['•', 'Hari Krismas', '', 'Annual Leave'], $out['words']);
        $this->assertSame(['45m ✎', '3j', 'Rabu 2 Disember, hadir, masuk 09:45, lewat 45 minit · sebab: Hantar anak'], $out['late']);
        // At most two marks in a cell, every one in the words; no minutes in the report means just "late", never "? minutes".
        $this->assertSame(['lewat ◔', 'Jumaat 4 Disember, hadir, masuk 09:37, lewat, kurang jam (6.5 j) · sebab keluar: Klinik'], $out['three']);
        $this->assertSame(['⊘', 'Isnin 7 Disember, hadir, masuk 09:00, tiada clock-out'], $out['miss']);
        // The legend has only the keys that occur in the opened month.
        $this->assertSame(['holiday', 'late', 'leave', 'miss', 'off', 'open', 'paid', 'present', 'remark', 'short'], $out['legend']);
        $this->assertSame(['•', 'CU', 'C'], $out['syms']);
        $this->assertSame('Jumaat 25 Disember, Hari Krismas', $out['holiday']);
        $this->assertSame('menunggu', $out['cell']);
        $this->assertSame('2026-12-09', $out['picked']);
        $this->assertSame([0, 2], [$out['unpaid'], $out['paid']]);
        $this->assertSame([['Terlupa clock in', 2]], $out['remarks']);
    }

    /** One list (spec 26, 27) in node: the filter menu's counts, a lens filter, the reference people, and progress on days to decide only. */
    public function test_the_list_filters_by_lens_and_keeps_reference_people_out_of_progress(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed on this runner.');
        }
        preg_match('/<script>(.*?)<\/script>/s', file_get_contents(resource_path('views/partials/payroll/process/absent-leave-popup.blade.php')), $m);

        $js = $m[1].<<<'JS'
            globalThis.document = { querySelectorAll: () => [] };
            const s = Object.assign(absentLeave('', '', '', '/report'), {
                absentOn: {}, absentFor: 'k', absentQ: '', step: 3, period: '2026-12', $nextTick: f => f(), $store: { ui: { lang: 'ms' } },
                absent: { loading: false, people: [
                    { id: 1, name: 'Ali', days: [{ date: '2026-12-08' }, { date: '2026-12-09' }], decisions: { '2026-12-09': { decision: 'paid', remark: 'MC' } }, leave: {} },
                    { id: 2, name: 'Bala', days: [{ date: '2026-12-10' }], decisions: {}, leave: {} },
                ] },
                includedIds: () => [1, 2, 3, 4], absentKey: (p, d) => p.id + '|' + d.date, absentWanted: () => true, t: (en, ms) => ms,
                absentPeople() { return this.absent.people; },
            });
            s.att = { key: 'k', counts: { late: { 1: 2, 3: 1, 5: 4 }, short: { 4: 1 }, miss: {}, remark: { 3: 1 } }, from: '2026-12-01', to: '2026-12-28', loading: false, error: false,
                people: [{ id: 1, name: 'Ali' }, { id: 3, name: 'Chong' }, { id: 4, name: 'Devi' }, { id: 5, name: 'Off run' }].map(x => ({ ...x, days: [], decisions: {}, leave: {}, ref: true })) };
            const names = list => list.map(p => p.name);
            const out = { counts: ['all', 'undecided', 'late', 'short', 'miss', 'remark'].map(f => s.absentFilterCount(f)) };
            out.allShown = names(s.absentShown()); out.allRef = names(s.absentRefPeople());
            out.words = [s.absentLensWords(s.att.people[1]), s.absentLensWords(s.absent.people[1])];
            out.left = s.absentLeft(); out.everyoneAll = s.absentTickCount(s.absentEveryone());
            s.absentFilter = 'late'; out.everyoneLate = s.absentTickCount(s.absentEveryone()); out.lateShown = names(s.absentShown()); out.lateRef = names(s.absentRefPeople()); out.url = s.attReportUrl();
            s.absentFilter = 'undecided'; out.everyoneUndecided = s.absentTickCount(s.absentEveryone()); out.undecidedRef = names(s.absentRefPeople()); out.undecidedShown = names(s.absentShown());
            out.leftAfter = s.absentLeft();
            console.log(JSON.stringify(out));
            JS;

        $result = Process::run(['node', '-e', $js]);
        $this->assertTrue($result->successful(), $result->errorOutput());
        $out = json_decode($result->output(), true);

        // Semua and Perlu diputuskan count absent days; the lenses count their days for people in the run (5 is not).
        $this->assertSame([3, 2, 3, 1, 0, 1], $out['counts']);
        $this->assertSame(['Ali', 'Bala'], $out['allShown']);
        // Reference: in a lens, in the run, with no day to decide (Ali has absent days, so he is not repeated).
        $this->assertSame(['Chong', 'Devi'], $out['allRef']);
        $this->assertSame(['1 lewat · 1 ada catatan', ''], $out['words']);
        $this->assertSame(['Ali'], $out['lateShown']);
        $this->assertSame(['Chong'], $out['lateRef']);
        $this->assertSame('/report?gran=custom&from=2026-12-01&to=2026-12-28&lens=late', $out['url']);
        $this->assertSame([], $out['undecidedRef']);
        $this->assertSame(['Ali', 'Bala'], $out['undecidedShown']);
        // The lock and progress count only days to decide, whatever the filter or the reference people.
        $this->assertSame([2, 2], [$out['left'], $out['leftAfter']]);
        // Select all for everyone (hidden at 0) stays under Semua and Perlu diputuskan, never under a lens: it would tick absent days.
        $this->assertSame([2, 0, 2], [$out['everyoneAll'], $out['everyoneLate'], $out['everyoneUndecided']]);
    }

    /** The run form's Enter guard in node: ordinary buttons and textareas keep Enter; fields, submit buttons and the rest never submit. */
    public function test_enter_presses_ordinary_buttons_but_never_submits_the_run_form(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed on this runner.');
        }
        preg_match('/<script>(.*?)<\/script>/s', file_get_contents(resource_path('views/partials/payroll/process/wizard.blade.php')), $m);

        $js = $m[1].<<<'JS'
            const w = payrollWizard({ people: [], leavers: [], outside: [], pcbByPeriod: {}, bonusByPeriod: {}, company: 'Acme', employerGaps: [], results: false, absentUrl: '', previewUrl: '', reviewStoreKey: 'k', monthlyRunPeriods: [],
                old: { period: '2026-12', kind: '', payment_date: '', employee_id: '', remarks: '', mid_month_basis: 'cutoff', mid_month_value: '15', pulls: {}, pull_remarks: {} } });
            const blocked = (tagName, type) => { let stopped = false; w.enterGuard({ target: { tagName, type }, preventDefault: () => { stopped = true; } }); return stopped; };
            console.log(JSON.stringify([blocked('BUTTON', 'button'), blocked('TEXTAREA', 'textarea'), blocked('BUTTON', 'submit'), blocked('INPUT', 'text'),
                blocked('INPUT', 'search'), blocked('INPUT', 'checkbox'), blocked('SELECT', 'select-one'), blocked('A', '')]));
            JS;

        $result = Process::run(['node', '-e', $js]);
        $this->assertTrue($result->successful(), $result->errorOutput());
        $this->assertSame([false, false, true, true, true, true, true, true], json_decode($result->output(), true));
    }

    /** The wizard's saved review in node with a fake localStorage: no typed text, each entry checked on its own, and the clean-up rules. */
    public function test_the_saved_review_keeps_no_typed_text_survives_damaged_entries_and_cleans_up(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed on this runner.');
        }
        $blade = file_get_contents(resource_path('views/partials/payroll/process/wizard.blade.php'));
        preg_match('/<script>\s*(\/\*\*.*?function payrollWizard.*?)<\/script>/s', $blade, $m);

        $js = <<<'JS'
            const store = new Map();
            globalThis.localStorage = { get length() { return store.size; }, key: i => [...store.keys()][i] ?? null, getItem: k => store.has(k) ? store.get(k) : null,
                setItem: (k, v) => store.set(k, String(v)), removeItem: k => store.delete(k) };
            globalThis.fetch = () => new Promise(() => {});
            const day = 86400000, now = Date.now(), P = 'amanahku-payroll-review:1:7:';
            const good = (period, extra = {}) => ({ period, kind: 'monthly', paymentDate: period + '-28', pulls: { absent: true, overtime: true }, method: 'all', selection: [1, 2, 3], off: [2], additional: [], ticks: ['1|' + period + '-04'], decided: 1, total: 3, savedAt: now - day, ...extra });
            store.set(P + '2026-10', JSON.stringify(good('2026-10', { remarks: 'Ali bonus RM500', remarksBy: { fixed: { 1: 'RM 300' } }, savedAt: now - 2 * day })));
            store.set(P + '2026-09', '{not json');
            store.set(P + '2026-08', JSON.stringify(good('2026-08', { ticks: 'x', selection: 'y', pulls: 'abc' })));
            store.set(P + '2026-07', JSON.stringify(good('2026-07', { savedAt: now - 61 * day })));
            store.set(P + '2026-11', JSON.stringify(good('2026-11')));
            store.set(P + '2026-06', JSON.stringify(good('2026-06', { decided: 3, total: 3 })));
            store.set('amanahku-payroll-review:1:77:2026-10', JSON.stringify(good('2026-10', { savedAt: now })));
            const seed = { people: [{ id: 1 }, { id: 2 }, { id: 3 }], leavers: [], outside: [], pcbByPeriod: {}, bonusByPeriod: {}, company: 'Acme', employerGaps: [], results: false,
                absentUrl: '', previewUrl: '', reviewStoreKey: 'amanahku-payroll-review:1:7', monthlyRunPeriods: ['2026-11'],
                old: { period: '2026-12', kind: '', payment_date: '2026-12-31', employee_id: '', remarks: '', mid_month_basis: 'cutoff', mid_month_value: '15', pulls: { fixed: false, overtime: false, claims: false, unpaid: false, absent: false }, pull_remarks: {} } };
            const w = Object.assign(payrollWizard(seed), { $store: { ui: { lang: 'en' } }, $nextTick: f => f() });
            const out = {};

            // Each entry on its own: only the valid, unfinished, unprocessed, recent one of this user is offered; the rest are removed.
            out.offered = w.reviewSaved().map(v => v.period);
            out.left = [...store.keys()].sort();
            out.rewritten = JSON.parse(store.get(P + '2026-10'));

            // A bad entry changes nothing at all.
            const before = JSON.stringify({ period: w.period, kind: w.kind, pulls: w.pulls, step: w.step, selection: w.selection });
            w.reviewContinue(good('2026-08', { selection: 'y', ticks: 'x' }));
            out.unchanged = before === JSON.stringify({ period: w.period, kind: w.kind, pulls: w.pulls, step: w.step, selection: w.selection });

            // Continue the old entry with notes: everything comes back, and HR is told notes must be typed again.
            w.reviewContinue(w.reviewOpen());
            out.continued = { period: w.period, kind: w.kind, step: w.step, pulls: w.pulls, off: w.selection.filter(id => ! w.on[id]), notes: w.reviewNotesLost, ticks: w.reviewTicks };

            // Saving with typed notes stores only that there were notes, never the text.
            Object.assign(w, { period: '2026-12', kind: 'monthly', step: 3, pulls: { ...w.pulls, absent: true }, remarks: 'Ali bonus RM500', reviewTicks: null, absentFor: '2026-12|monthly|' });
            w.remarksBy.fixed = { 1: 'RM 300' };
            w.absent = { loading: false, error: false, until: null, people: [{ id: 1, days: [{ date: '2026-12-03' }, { date: '2026-12-04' }], decisions: { '2026-12-03': { decision: 'paid', remark: 'x' } } }] };
            w.absentOn = { '1|2026-12-04': true };
            w.reviewSave();
            out.saved = store.get(P + '2026-12');

            // Every day decided: the entry goes.
            w.absent.people[0].decisions['2026-12-04'] = { decision: 'unpaid' };
            w.reviewSave();
            out.afterDone = store.has(P + '2026-12');
            console.log(JSON.stringify(out));
            JS;

        $result = Process::run(['node', '-e', $m[1].$js]);
        $this->assertTrue($result->successful(), $result->errorOutput());
        $out = json_decode($result->output(), true);

        $this->assertSame(['2026-10'], $out['offered']);
        // Damaged, wrong types, older than 60 days, processed and finished are removed; another user's entry is left alone and never read.
        $this->assertSame(['amanahku-payroll-review:1:77:2026-10', 'amanahku-payroll-review:1:7:2026-10'], $out['left']);
        $this->assertArrayNotHasKey('remarks', $out['rewritten']);
        $this->assertArrayNotHasKey('remarksBy', $out['rewritten']);
        $this->assertTrue($out['rewritten']['hadNotes']);
        $this->assertTrue($out['unchanged']);
        $this->assertSame(['period' => '2026-10', 'kind' => 'monthly', 'step' => 3], array_intersect_key($out['continued'], array_flip(['period', 'kind', 'step'])));
        $this->assertTrue($out['continued']['pulls']['absent'] && $out['continued']['pulls']['overtime']);
        $this->assertSame([2], $out['continued']['off']);
        $this->assertTrue($out['continued']['notes']);
        $this->assertStringNotContainsString('Ali', $out['saved']);
        $this->assertStringNotContainsString('RM', $out['saved']);
        $saved = json_decode($out['saved'], true);
        $this->assertTrue($saved['hadNotes']);
        $this->assertSame(['1|2026-12-04'], $saved['ticks']);
        $this->assertFalse($out['afterDone']);
    }

    public function test_the_skipped_line_is_on_the_list_and_in_the_popup_in_both_languages(): void
    {
        $line = file_get_contents(resource_path('views/partials/payroll/process/absent-skipped.blade.php'));
        $this->assertStringContainsString("' hari sudah diputuskan oleh orang lain dan tidak diubah.'", $line);
        $this->assertStringContainsString("' days were already decided by someone else and were not changed.'", $line);
        // One day reads in the singular in English.
        $this->assertStringContainsString("absentSkipped === 1 ? '1 day was already decided by someone else and was not changed.'", $line);
        $this->assertStringContainsString('role="status"', $line);
        $this->assertStringContainsString("@include('partials.payroll.process.absent-skipped')", file_get_contents(resource_path('views/partials/payroll/process/wizard-selected.blade.php')));
        $this->assertStringContainsString("@include('partials.payroll.process.absent-skipped', ['inPopup' => true])", file_get_contents(resource_path('views/partials/payroll/process/absent-leave-popup.blade.php')));
    }
}
