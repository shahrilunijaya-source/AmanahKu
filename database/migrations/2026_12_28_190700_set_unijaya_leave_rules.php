<?php

declare(strict_types=1);

use App\Models\LeaveType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The leave rules Adri set for Unijaya on 28 Dec 2026, in place before the 1 January
 * rollover: Annual 0y 15 / 5y 18 with at most 7 days carried, Medical 0y 14 / 2y 18 /
 * 5y 22, Emergency deducting from Annual.
 *
 * Unijaya only, found by its production slug (the one 2026_09_11 and 2026_09_29 use).
 * A leave type is matched only by its exact live name (Annual Leave, Medical, Emergency),
 * and only when exactly one type in the workspace has it; anything else is left for HR on Leave Setup, and
 * leave:year-report says what is still missing. A value is filled only where it is still
 * empty, so nothing HR has set is overwritten, and running it twice changes nothing.
 * Every value written is an audit row; down() puts back only what up() wrote and HR has
 * not changed since, and audits that too. No leave balance or request is touched.
 */
return new class extends Migration
{
    private const SLUG = 'unijaya-resources-sdn-bhd';

    private const ACTION = 'Set leave rule (release 2026-12-28)';

    /**
     * The live names (Adri's screenshots of the Apply form, 28 Dec 2026), lower case.
     *
     * @var array<string, list<string>>
     */
    private const NAMES = [
        'annual' => ['annual leave'],
        'medical' => ['medical'],
        'emergency' => ['emergency'],
    ];

    public function up(): void
    {
        $tenantId = DB::table('tenants')->where('slug', self::SLUG)->value('id');
        if ($tenantId === null) {
            return;
        }

        $annual = $this->typeFor($tenantId, 'annual');
        $medical = $this->typeFor($tenantId, 'medical');
        $emergency = $this->typeFor($tenantId, 'emergency');

        DB::transaction(function () use ($tenantId, $annual, $medical, $emergency): void {
            if ($annual !== null) {
                $this->fill($tenantId, $annual, 'service_tiers', json_encode([['years' => 0, 'days' => 15], ['years' => 5, 'days' => 18]]));
                $this->fill($tenantId, $annual, 'max_carry_forward', '7');
            }
            if ($medical !== null) {
                $this->fill($tenantId, $medical, 'service_tiers', json_encode([['years' => 0, 'days' => 14], ['years' => 2, 'days' => 18], ['years' => 5, 'days' => 22]]));
            }
            if ($emergency !== null && $annual !== null) {
                $this->fill($tenantId, $emergency, 'deducts_from_leave_type_id', (string) $annual->id);
            }
        });
    }

    public function down(): void
    {
        // Same refusal as 2026_12_28_190653's down(), checked here first: a rollback that
        // reaches that migration must stop before this one has changed anything.
        if (DB::table('leave_balances')->whereNotNull('year')->where('year', '!=', 2026)->exists()) {
            throw new RuntimeException('leave_balances holds years other than 2026; restore the pre-migration dump instead of rolling back.');
        }

        $tenantId = DB::table('tenants')->where('slug', self::SLUG)->value('id');
        if ($tenantId === null) {
            return;
        }

        DB::transaction(function () use ($tenantId): void {
            $written = DB::table('audit_logs')->where('tenant_id', $tenantId)->where('action', self::ACTION)->get();

            foreach ($written as $log) {
                $type = DB::table('leave_types')->where('id', $log->subject_id)->first();
                if ($type === null || ! $this->same($type->{$log->field}, $log->new_value)) {
                    continue;
                }

                DB::table('leave_types')->where('id', $type->id)->update([$log->field => null, 'updated_at' => now()]);
                $this->audit($tenantId, 'Reverted leave rule (rollback of 2026-12-28 release)', $type, $log->field, $log->new_value, null);
            }
        });
    }

    private function typeFor(int $tenantId, string $role): ?object
    {
        $matches = DB::table('leave_types')->where('tenant_id', $tenantId)->get()
            ->filter(fn (object $t) => in_array(mb_strtolower(trim((string) $t->name)), self::NAMES[$role], true));

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function fill(int $tenantId, object $type, string $field, string $value): void
    {
        if ($type->{$field} !== null) {
            return;
        }

        DB::table('leave_types')->where('id', $type->id)->whereNull($field)->update([$field => $value, 'updated_at' => now()]);
        $this->audit($tenantId, self::ACTION, $type, $field, null, $value);
    }

    private function audit(int $tenantId, string $action, object $type, string $field, ?string $old, ?string $new): void
    {
        DB::table('audit_logs')->insert([
            'tenant_id' => $tenantId,
            'user_id' => null,
            'actor_name' => 'System (release)',
            'action' => $action,
            'target' => mb_substr($type->name.' · '.$this->label($field).' · '.$this->readable($field, $old).' → '.$this->readable($field, $new), 0, 255),
            'subject_type' => LeaveType::class,
            'subject_id' => $type->id,
            'field' => $field,
            'old_value' => $old,
            'new_value' => $new,
            'source' => 'migration',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function label(string $field): string
    {
        return ['service_tiers' => 'days by years of service', 'max_carry_forward' => 'max carry forward', 'deducts_from_leave_type_id' => 'deducts from'][$field] ?? $field;
    }

    /** What HR reads in the audit log: the rule in words, the type by name, never raw JSON or an id. */
    private function readable(string $field, ?string $value): string
    {
        if ($value === null) {
            return 'empty';
        }

        return match ($field) {
            'service_tiers' => LeaveType::tiersText((array) json_decode($value, true)),
            'deducts_from_leave_type_id' => (string) (DB::table('leave_types')->where('id', $value)->value('name') ?? $value),
            default => $value,
        };
    }

    /** A stored value against the one written: JSON compared decoded, numbers as numbers. */
    private function same(mixed $stored, ?string $written): bool
    {
        if ($stored === null || $written === null) {
            return $stored === $written;
        }

        $decoded = json_decode((string) $stored, true);

        return is_array($decoded)
            ? $decoded == json_decode($written, true)
            : abs((float) $stored - (float) $written) < 0.001;
    }
};
