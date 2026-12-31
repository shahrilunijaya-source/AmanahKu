<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\ProfileTestQuestion;
use App\Services\FeatureManager;
use App\Tenancy\CurrentTenant;

/**
 * Derives an employee's profile-completeness state on read — there is no stored
 * "complete" flag (mirrors how SetupController computes company setup from live
 * data). Powers the first-login wizard gate, the resume-point, and the dashboard
 * nudge.
 *
 * Two tiers:
 *   - ESSENTIAL (identity core + contact/emergency): hard-gated by
 *     EnsureProfileComplete so HR always has a usable record. ~2 minutes.
 *   - FULL (all four groups): the 100% target the nudge chases. Never blocks the
 *     daily-driver flows (clock-in, board).
 */
class ProfileCompletion
{
    /** @var array<int, int>|null */
    private ?array $workingStyleQuestions = null;

    /** Employee columns that make up the hard-gated essential set. */
    private const ESSENTIAL_FIELDS = [
        'nric', 'date_of_birth', 'phone', 'address',
        'emergency_contact_name', 'emergency_contact_phone',
    ];

    /**
     * True once every essential field is filled. This is the only tier that blocks
     * app access (via EnsureProfileComplete).
     */
    public function essentialDone(Employee $employee): bool
    {
        foreach (self::ESSENTIAL_FIELDS as $field) {
            if (blank($employee->{$field})) {
                return false;
            }
        }

        return true;
    }

    /**
     * The four completeness groups, each {key, label, label_ms, done, essential}.
     * The bank group is dropped when the payroll module is off for the tenant, so a
     * company that doesn't run payroll can still reach 100%. The same goes for the
     * personality half of the certs group when the Profile Test is off.
     *
     * @return array<int, array{key:string,label:string,label_ms:string,done:bool,essential:bool}>
     */
    public function groups(Employee $employee): array
    {
        $groups = [
            [
                'key' => 'identity',
                'label' => 'Identity',
                'label_ms' => 'Identiti',
                'done' => filled($employee->nric) && filled($employee->date_of_birth)
                    && filled($employee->gender) && filled($employee->marital_status),
                'essential' => true,
            ],
            [
                'key' => 'contact',
                'label' => 'Contact & emergency',
                'label_ms' => 'Hubungan & kecemasan',
                'done' => filled($employee->phone) && filled($employee->address)
                    && filled($employee->emergency_contact_name) && filled($employee->emergency_contact_phone),
                'essential' => true,
            ],
        ];

        if ($this->payrollEnabled()) {
            $groups[] = [
                'key' => 'bank',
                'label' => 'Bank & statutory',
                'label_ms' => 'Bank & berkanun',
                'done' => $this->bankDone($employee),
                'essential' => false,
            ];
        }

        // With the Profile Test off nobody can take it, so it drops out of this group.
        $profileTest = $this->profileTestEnabled();
        $groups[] = [
            'key' => 'certs',
            'label' => $profileTest ? 'Certificates & personality' : 'Certificates',
            'label_ms' => $profileTest ? 'Sijil & personaliti' : 'Sijil',
            'done' => $this->certsDone($employee) && (! $profileTest || $this->personalityDone($employee)),
            'essential' => false,
        ];

        return $groups;
    }

    /** Whole-profile completion percentage across the applicable groups. */
    public function percent(Employee $employee): int
    {
        $groups = $this->groups($employee);
        $done = count(array_filter($groups, fn ($g) => $g['done']));

        return (int) round($done / max(count($groups), 1) * 100);
    }

    /** True only when every applicable group is done (the 100% target). */
    public function fullyComplete(Employee $employee): bool
    {
        foreach ($this->groups($employee) as $group) {
            if (! $group['done']) {
                return false;
            }
        }

        return true;
    }

    /**
     * The keys of the groups still outstanding — drives the wizard's resume point
     * and the nudge's "what's left" copy.
     *
     * @return array<int, string>
     */
    public function missing(Employee $employee): array
    {
        return array_values(array_map(
            fn ($g) => $g['key'],
            array_filter($this->groups($employee), fn ($g) => ! $g['done']),
        ));
    }

    /**
     * Compact summary for the dashboard nudge card + shared context. Runs on every
     * screen render, so groups() is computed exactly once and everything else is
     * derived from that array — never re-query per derived value.
     */
    public function summary(Employee $employee): array
    {
        $groups = $this->groups($employee);
        $done = count(array_filter($groups, fn ($g) => $g['done']));
        $total = max(count($groups), 1);

        return [
            'pct' => (int) round($done / $total * 100),
            'essentialDone' => $this->essentialDone($employee),
            'complete' => $done === count($groups),
            'missing' => array_values(array_map(
                fn ($g) => $g['key'],
                array_filter($groups, fn ($g) => ! $g['done']),
            )),
            'groups' => $groups,
        ];
    }

    /**
     * What is missing, one entry per item, for the "To fill in or update" card and the numbers on the profile's
     * group bar. Built from the same four groups as groups(): identity, contact, bank and statutory, certificates
     * and personality. `by` says who can fill it in (the person, or HR), `group` and `section` where it lives on the
     * profile, `tab` the old tab key that opens it for editing (null when it is filled somewhere else).
     *
     * @return array<int, array{key:string,label:string,label_ms:string,group:string,section:string,by:string,edit:?string}>
     */
    public function missingItems(Employee $employee): array
    {
        $items = [];
        $add = function (string $key, string $en, string $ms, string $group, string $section, string $by, ?string $edit = null) use (&$items): void {
            $items[] = ['key' => $key, 'label' => $en, 'label_ms' => $ms, 'group' => $group, 'section' => $section, 'by' => $by, 'edit' => $edit];
        };

        foreach ([
            ['nric', 'NRIC', 'No. KP', 'hr'], ['date_of_birth', 'Date of birth', 'Tarikh lahir', 'person'],
            ['gender', 'Gender', 'Jantina', 'person'], ['marital_status', 'Marital status', 'Status perkahwinan', 'person'],
            ['phone', 'Phone', 'Telefon', 'person'], ['address', 'Address', 'Alamat', 'person'],
            ['emergency_contact_name', 'Emergency contact name', 'Nama kenalan kecemasan', 'person'],
            ['emergency_contact_phone', 'Emergency contact phone', 'Telefon kenalan kecemasan', 'person'],
        ] as [$field, $en, $ms, $by]) {
            if (blank($employee->{$field})) {
                $add($field, $en, $ms, 'personal', 'personal', $by, 'personal');
            }
        }

        if ($this->payrollEnabled()) {
            $employee->loadMissing('salaryStructure');
            $s = $employee->salaryStructure;
            foreach ([['bank_name', 'Bank name', 'Nama bank'], ['bank_account_no', 'Bank account no.', 'No. akaun bank'], ['epf_no', 'EPF no.', 'No. KWSP'], ['socso_no', 'SOCSO no.', 'No. PERKESO']] as [$field, $en, $ms]) {
                if ($s === null || blank($s->{$field})) {
                    $add($field, $en, $ms, 'pay', 'bank', 'hr', in_array($field, ['epf_no', 'socso_no'], true) ? 'statutory' : 'bank');
                }
            }
        }

        if (! $this->certsDone($employee)) {
            $add('certificate', 'Certificate', 'Sijil', 'personal', 'experience', 'person');
        }
        if ($this->profileTestEnabled() && ! $this->personalityDone($employee)) {
            $add('personality', 'Profile test', 'Ujian profil', 'overview', 'overview', 'person');
        }

        return $items;
    }

    private function bankDone(Employee $employee): bool
    {
        $employee->loadMissing('salaryStructure');
        $s = $employee->salaryStructure;

        return $s !== null
            && filled($s->bank_name) && filled($s->bank_account_no)
            && filled($s->epf_no) && filled($s->socso_no);
    }

    private function certsDone(Employee $employee): bool
    {
        $this->loadExistenceFlags($employee);

        return (bool) $employee->has_certificate;
    }

    /**
     * True once the employee has submitted the profile test AND answered every
     * working-style question currently in the bank. Answer count, not a stored
     * flag: when HR adds a question, everyone who took the older, shorter test
     * falls back below 100% and the dashboard nudge sends them to retake it.
     * An empty question bank is vacuously answered, so a tenant running only the
     * "About yourself" tab still reaches 100%.
     */
    public function personalityDone(Employee $employee): bool
    {
        $employee->loadMissing('profileTestResult');
        $result = $employee->profileTestResult;

        if ($result === null || $result->submitted_at === null) {
            return false;
        }

        $live = $this->workingStyleQuestionIds();

        // Match answers against the LIVE question ids. A raw count would let an answer
        // to a since-deleted question stand in for one HR added afterwards.
        $answered = array_filter(
            (array) $result->working_style_answers,
            fn ($option, $questionId) => filled($option) && in_array((int) $questionId, $live, true),
            ARRAY_FILTER_USE_BOTH,
        );

        return count($answered) >= count($live);
    }

    /**
     * Ids of the global working-style question bank, resolved once per instance.
     *
     * @return array<int, int>
     */
    private function workingStyleQuestionIds(): array
    {
        return $this->workingStyleQuestions ??= ProfileTestQuestion::where('section', 'working_style')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Load the certificate existence flag (AK-PERF-01). summary() runs on every
     * screen render, so the boolean is cached on the model and certsDone() is free
     * after the first call.
     */
    private function loadExistenceFlags(Employee $employee): void
    {
        if (isset($employee->has_certificate)) {
            return;
        }

        $employee->loadExists([
            // An HR-only file is not the staff member's to count (staff folder rules).
            'documents as has_certificate' => fn ($q) => $q->where('category', 'Certificate')->where('visibility', EmployeeDocument::STAFF_CAN_SEE),
        ]);
    }

    private function payrollEnabled(): bool
    {
        $tenant = app(CurrentTenant::class)->get();

        return $tenant !== null && app(FeatureManager::class)->screenAllowed($tenant, 'payroll');
    }

    private function profileTestEnabled(): bool
    {
        $tenant = app(CurrentTenant::class)->get();

        return $tenant !== null && app(FeatureManager::class)->screenAllowed($tenant, 'profile-test');
    }
}
