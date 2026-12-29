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

        // The box only renders for an open day; a decided one gets Change instead: open and done people in the list, and the popup.
        $this->assertSame(3, substr_count($html, '<template x-if="absentIsOpen(p, d)"><input type="checkbox"')
            + substr_count($html, '<template x-if="absentIsOpen(popupPerson(), d)"><input type="checkbox"'));
        $this->assertStringContainsString("t('Change', 'Ubah')", $html);
        $this->assertStringContainsString("'Ubah keputusan untuk ' + absentDay(d.date)", $html);
        // Enter works on Change as well as Space (the wizard form swallows Enter).
        $this->assertStringContainsString('@keydown.enter.prevent.stop="absentChange(p, d, $el)"', $html);
        // A day shows a leave note only when there is a request: no "Not decided" or "No request" on each day any more.
        $this->assertStringContainsString('<span x-show="absentDayNote(p, d)" class="pw-absent-note"', $html);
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
