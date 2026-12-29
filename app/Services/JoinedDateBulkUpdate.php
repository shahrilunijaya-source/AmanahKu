<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Bulk joined date update from the Excel template on Add & Import Staff. Rows match by the
 * template's ID column, or by Staff ID when ID is blank, never by name or email, and only
 * against current staff of the given tenant that the user may see ($visibleIds: the
 * directory's own list, data scope applied). Each change goes through
 * EmploymentRecordService::correctJoinedDate, the same rule and path as the profile edit.
 */
final class JoinedDateBulkUpdate
{
    /** @var list<string> */
    public const HEADER = ['ID', 'Staff ID', 'Name', 'Current joined date', 'New joined date (day first: 05/11/2018 is 5 November 2018)', 'Current confirmation date', 'New confirmation date (day first, optional)'];

    /** The pasted-date columns, formatted as Text in the template. */
    public const NEW_DATE_COLUMN = 4;

    public const NEW_CONFIRMATION_COLUMN = 6;

    /** Text-formatted empty rows below the staff, for people added to the sheet by hand. */
    public const BLANK_ROWS = 100;

    public function __construct(private readonly EmploymentRecordService $records) {}

    /**
     * Template rows: every current staff member with today's joined date and a blank column to paste into.
     *
     * @return list<list<string|int|null>>
     */
    /** @param  list<int>  $visibleIds */
    public function templateRows(int $tenantId, array $visibleIds): array
    {
        return $this->staff($tenantId, $visibleIds)->sortBy([['staff_id', 'asc'], ['name', 'asc']])
            ->map(fn (Employee $e) => [$e->id, (string) $e->staff_id, $e->name, $e->joined_at?->format('d/m/Y') ?? '', null, $e->confirmed_at?->format('d/m/Y') ?? '', null])
            ->values()->all();
    }

    /**
     * What the uploaded sheet would do, row by row. Nothing is written. The confirmation
     * columns are optional: a template from before they existed still works.
     *
     * @param  array<int, array<int, string|float|DateTimeImmutable>>  $sheet  Xlsx::read() output
     * @param  list<int>  $visibleIds
     * @return array{rows: list<array{row: int, staff_id: string, name: string, current: ?string, new: ?string, current_confirmed: ?string, new_confirmed: ?string, outcome: string, reason: ?string}>, changes: list<array{id: int, from: ?string, to: ?string, confirmed_from: ?string, confirmed_to: ?string}>}
     *
     * @throws UnexpectedValueException when the sheet is not the template
     */
    public function preview(array $sheet, int $tenantId, array $visibleIds): array
    {
        $headerRow = array_key_first(array_filter($sheet));
        $columns = [];
        foreach ($headerRow === null ? [] : $sheet[$headerRow] as $index => $cell) {
            $columns[(string) preg_replace('/[^a-z]/', '', strtolower(is_string($cell) ? $cell : ''))] ??= $index;
        }
        $newColumn = collect($columns)->first(fn (int $index, string $key) => str_starts_with($key, 'newjoineddate'));
        $confirmedColumn = collect($columns)->first(fn (int $index, string $key) => str_starts_with($key, 'newconfirmationdate'));
        $idColumn = $columns['id'] ?? null;
        $staffColumn = $columns['staffid'] ?? null;
        if ($newColumn === null || ($idColumn === null && $staffColumn === null)) {
            throw new UnexpectedValueException(app()->isLocale('ms')
                ? 'Ini bukan templat tarikh mula kerja. Muat turun templat dan tampal tarikh ke dalam lajur "New joined date".'
                : 'This is not the joined date template. Download the template and paste the dates into its "New joined date" column.');
        }

        $staff = $this->staff($tenantId, $visibleIds);
        $byId = $staff->keyBy('id');
        $byStaffId = $staff->filter(fn (Employee $e) => filled($e->staff_id))->keyBy(fn (Employee $e) => mb_strtolower((string) $e->staff_id));

        $rows = [];
        $matched = [];
        $rowEmployee = [];
        foreach ($sheet as $number => $cells) {
            if ($number <= $headerRow || $cells === []) {
                continue;
            }
            $idCell = self::plain($cells[$idColumn] ?? null);
            $staffCell = self::plain($cells[$staffColumn] ?? null);
            $row = ['row' => $number, 'staff_id' => $staffCell, 'name' => self::plain($cells[$columns['name'] ?? -1] ?? null), 'current' => null, 'new' => null, 'current_confirmed' => null, 'new_confirmed' => null, 'outcome' => 'error', 'reason' => null];

            $employee = null;
            if ($idCell !== '') {
                $employee = ctype_digit($idCell) ? $byId->get((int) $idCell) : null;
                if ($employee === null) {
                    $rows[] = ['reason' => app()->isLocale('ms') ? "Staf tidak dikenali: ID {$idCell} bukan staf semasa syarikat ini." : "Unknown staff: ID {$idCell} is not a current staff member of this company."] + $row;

                    continue;
                }
                if ($staffCell !== '' && mb_strtolower($staffCell) !== mb_strtolower((string) $employee->staff_id)) {
                    $rows[] = ['reason' => app()->isLocale('ms') ? "Staff ID {$staffCell} tidak sepadan dengan ID {$idCell}, iaitu {$employee->staff_id}. Guna templat baharu." : "Staff ID {$staffCell} does not match ID {$idCell}, which is {$employee->staff_id}. Use a fresh template."] + $row;

                    continue;
                }
            } elseif ($staffCell !== '') {
                $employee = $byStaffId->get(mb_strtolower($staffCell));
                if ($employee === null) {
                    $rows[] = ['reason' => app()->isLocale('ms') ? "Staf tidak dikenali: Staff ID {$staffCell} bukan staf semasa syarikat ini." : "Unknown staff: Staff ID {$staffCell} is not a current staff member of this company."] + $row;

                    continue;
                }
            } else {
                $rows[] = ['reason' => app()->isLocale('ms') ? 'Tiada ID atau Staff ID pada baris ini.' : 'No ID or Staff ID on this row.'] + $row;

                continue;
            }

            $rowEmployee[count($rows)] = $employee->id;
            $matched[$employee->id][] = count($rows);
            $row = ['staff_id' => (string) $employee->staff_id, 'name' => $employee->name, 'current' => $employee->joined_at?->toDateString(), 'current_confirmed' => $employee->confirmed_at?->toDateString()] + $row;
            [$date, $error] = self::parseDate($cells[$newColumn] ?? null);
            [$confirmed, $confirmedError] = $confirmedColumn === null ? [null, null] : self::parseDate($cells[$confirmedColumn] ?? null);
            $row['new'] = $date;
            $row['new_confirmed'] = $confirmed;
            $joinedChanges = $date !== null && $date !== $row['current'];
            $confirmedChanges = $confirmed !== null && $confirmed !== $row['current_confirmed'];
            $ms = app()->isLocale('ms');
            // Both dates in one row: each is checked against the other's new value, the
            // confirmation first, as on the profile.
            $problem = $error ?? $confirmedError
                ?? ($confirmedChanges ? $this->records->confirmationDateProblem($employee, (string) $confirmed, $joinedChanges ? $date : null) : null)
                ?? ($joinedChanges ? $this->records->joinedDateProblem($employee, (string) $date, $confirmedChanges ? $confirmed : null) : null);
            $row = match (true) {
                $problem !== null => ['reason' => $problem] + $row,
                $joinedChanges || $confirmedChanges => ['outcome' => 'change'] + $row,
                $date === null && $confirmed === null => ['outcome' => 'unchanged', 'reason' => $ms ? 'Tiada tarikh baharu, kekal seperti sedia ada.' : 'No new date, kept as it is.'] + $row,
                default => ['outcome' => 'unchanged', 'reason' => $ms ? 'Sama dengan tarikh semasa.' : 'Same as the current date.'] + $row,
            };
            $rows[] = $row;
        }

        // The same person twice: neither row is applied, whatever each says.
        foreach ($matched as $indexes) {
            if (count($indexes) > 1) {
                $numbers = implode(', ', array_map(fn (int $i) => $rows[$i]['row'], $indexes));
                foreach ($indexes as $i) {
                    $rows[$i] = ['outcome' => 'error', 'reason' => app()->isLocale('ms') ? "Staf ini muncul lebih daripada sekali (baris {$numbers}). Simpan satu baris sahaja." : "This staff member appears more than once (rows {$numbers}). Keep one row."] + $rows[$i];
                }
            }
        }

        $changes = [];
        foreach ($rows as $i => $row) {
            if ($row['outcome'] === 'change') {
                $changes[] = [
                    'id' => $rowEmployee[$i],
                    'from' => $row['current'], 'to' => $row['new'] !== $row['current'] ? $row['new'] : null,
                    'confirmed_from' => $row['current_confirmed'], 'confirmed_to' => $row['new_confirmed'] !== $row['current_confirmed'] ? $row['new_confirmed'] : null,
                ];
            }
        }

        return ['rows' => $rows, 'changes' => $changes];
    }

    /**
     * Apply a confirmed preview. Each change is re-checked against the live record: it must
     * still be current staff of this tenant with the joined and confirmation dates the
     * preview showed. A row's two dates are saved together or not at all.
     *
     * @param  list<array{id: int, from: ?string, to: ?string, confirmed_from?: ?string, confirmed_to?: ?string}>  $changes
     * @param  list<int>  $visibleIds
     * @return array{0: int, 1: list<string>} [applied, why each skipped change was skipped]
     */
    public function apply(array $changes, int $tenantId, array $visibleIds): array
    {
        [$applied, $skipped] = DB::transaction(function () use ($changes, $tenantId, $visibleIds) {
            $applied = 0;
            $skipped = [];
            $staff = $this->staff($tenantId, $visibleIds)->keyBy('id');
            foreach ($changes as $change) {
                $employee = $staff->get($change['id']);
                if ($employee === null) {
                    $skipped[] = app()->isLocale('ms') ? "ID {$change['id']} bukan lagi staf semasa." : "ID {$change['id']} is no longer a current staff member.";

                    continue;
                }
                if ($employee->joined_at?->toDateString() !== $change['from'] || (array_key_exists('confirmed_from', $change) && $employee->confirmed_at?->toDateString() !== $change['confirmed_from'])) {
                    $skipped[] = app()->isLocale('ms') ? "{$employee->name}: tarikh sudah berubah sejak pratonton." : "{$employee->name}: a date changed since the preview.";

                    continue;
                }
                try {
                    DB::transaction(function () use ($employee, $change) {
                        // Confirmation first, checked against the new joined date; the joined
                        // date's own check then sees the moved confirmation.
                        if (($change['confirmed_to'] ?? null) !== null) {
                            $this->records->correctConfirmationDate($employee, $change['confirmed_to'], request()->attributes->get('employee'), $change['to']);
                        }
                        if ($change['to'] !== null) {
                            $this->records->correctJoinedDate($employee, $change['to']);
                        }
                    });
                    $applied++;
                } catch (EmploymentTransitionException $ex) {
                    $skipped[] = "{$employee->name}: {$ex->getMessage()}";
                }
            }

            return [$applied, $skipped];
        });

        AuditLog::record('Bulk updated joined dates', $applied.' changed'.($skipped === [] ? '' : ', '.count($skipped).' skipped'));

        return [$applied, $skipped];
    }

    /**
     * A pasted date as Y-m-d: an Excel date cell, dd/mm/yyyy (day first; - or . also
     * accepted) or yyyy-mm-dd. Anything else is refused rather than guessed. Which dates are
     * allowed (future, before 1950, birth, resignation...) is EmploymentRecordService's rule.
     *
     * @return array{0: ?string, 1: ?string} [date or null when blank, error]
     */
    public static function parseDate(string|float|DateTimeImmutable|null $cell): array
    {
        if ($cell instanceof DateTimeImmutable) {
            $date = $cell->format('Y-m-d');
        } elseif ($cell === null || trim((string) $cell) === '') {
            return [null, null];
        } elseif (is_float($cell)) {
            return [null, app()->isLocale('ms') ? 'Bukan tarikh. Taip sebagai dd/mm/yyyy, contohnya 15/11/2018.' : 'Not a date. Type it as dd/mm/yyyy, for example 15/11/2018.'];
        } else {
            $text = mb_substr(trim($cell), 0, 40);
            if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $text, $m)) {
                [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            } elseif (preg_match('#^(\d{4})-(\d{2})-(\d{2})$#', $text, $m)) {
                [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            } else {
                return [null, app()->isLocale('ms') ? "Tarikh tidak jelas \"{$text}\". Guna dd/mm/yyyy, contohnya 15/11/2018." : "Unclear date \"{$text}\". Use dd/mm/yyyy, for example 15/11/2018."];
            }
            if (! checkdate($mo, $d, $y)) {
                return [null, app()->isLocale('ms') ? "\"{$text}\" bukan tarikh yang wujud." : "\"{$text}\" is not a real date."];
            }
            $date = sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }

        return [$date, null];
    }

    /**
     * Current staff of the tenant (checked explicitly, not through the global scope) that
     * the user may see.
     *
     * @param  list<int>  $visibleIds
     * @return Collection<int, Employee>
     */
    private function staff(int $tenantId, array $visibleIds): Collection
    {
        return Employee::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('archived_at')->whereIn('id', $visibleIds)->get();
    }

    /** An ID, Staff ID or name cell as short text (Excel stores a typed 12 as 12.0), capped so a huge cell never reaches a message or the session. */
    private static function plain(string|float|DateTimeImmutable|null $cell): string
    {
        return mb_substr(match (true) {
            $cell === null => '',
            is_float($cell) => floor($cell) === $cell && abs($cell) < PHP_INT_MAX ? (string) (int) $cell : (string) $cell,
            $cell instanceof DateTimeImmutable => $cell->format('Y-m-d'),
            default => trim($cell),
        }, 0, 60);
    }
}
