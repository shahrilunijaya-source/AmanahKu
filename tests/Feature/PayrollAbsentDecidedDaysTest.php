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

        // The box only renders for an open day; a decided one gets Change instead, in the list and in the popup.
        $this->assertSame(2, substr_count($html, '<template x-if="absentIsOpen(p, d)"><input type="checkbox"')
            + substr_count($html, '<template x-if="absentIsOpen(popupPerson(), d)"><input type="checkbox"'));
        $this->assertStringContainsString("t('Change', 'Ubah')", $html);
        $this->assertStringContainsString("'Ubah keputusan untuk ' + absentDay(d.date)", $html);
        // "4 of 6 decided" while days are open, then "✓ Done" and no Select all for that person.
        $this->assertStringContainsString("absentDecidedCount(p) + ' daripada ' + p.days.length + ' diputuskan'", $html);
        $this->assertStringContainsString('<label x-show="! absentDone(p)"', $html);
        $this->assertStringContainsString("t('Done', 'Selesai')", $html);
        // Select all for everyone, per person and in the popup, each with the count of days it reaches.
        $this->assertStringContainsString("t('Select all for everyone', 'Pilih semua untuk semua orang') + ' (' + absentTickCount(absentEveryone()) + ')'", $html);
        $this->assertStringContainsString('absentTickAll([popupPerson()], $event.target.checked, p => absentOpenDays(p))', $html);
        // The bar's Cancel puts reopened days back to their saved decision.
        $this->assertStringContainsString('@click="absentCancel()"', $html);
        $this->assertStringNotContainsString("absentCount(p) + ' / ' + absentTickable(p).length", $html);
    }

    /** Runs the real absentLeave() script in node: Select all, Change, Cancel and save on a mix of decided and open days. */
    public function test_select_all_never_reaches_a_decided_day_unless_it_was_opened_with_change(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed on this runner.');
        }
        preg_match('/<script>(.*?)<\/script>/s', file_get_contents(resource_path('views/partials/payroll/process/absent-leave-popup.blade.php')), $m);

        $js = $m[1].<<<'JS'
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
            globalThis.document = { querySelector: () => ({ content: 'tok' }) };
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
        $this->assertStringContainsString('role="status"', $line);
        $this->assertStringContainsString("@include('partials.payroll.process.absent-skipped')", file_get_contents(resource_path('views/partials/payroll/process/wizard-selected.blade.php')));
        $this->assertStringContainsString("@include('partials.payroll.process.absent-skipped', ['inPopup' => true])", file_get_contents(resource_path('views/partials/payroll/process/absent-leave-popup.blade.php')));
    }
}
