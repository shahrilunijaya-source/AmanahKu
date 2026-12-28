<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The release sets Adri's leave rules for the Unijaya workspace only, fills only empty
 * values, audits each one, is a no-op the second time, and rolls back only what it wrote.
 */
class UnijayaLeaveRulesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_28_190700_set_unijaya_leave_rules.php');
    }

    /** @return array<string, LeaveType> */
    private function typesFor(Tenant $tenant, array $overrides = []): array
    {
        app(CurrentTenant::class)->set($tenant);
        $types = [];
        foreach ([['Annual Leave', 16], ['Medical', 14], ['Emergency', 5], ['Unpaid', 0]] as [$name, $days]) {
            $types[$name] = LeaveType::create(['name' => $name, 'entitlement' => $days, 'is_unplanned' => $name === 'Emergency', 'is_unpaid' => $name === 'Unpaid'] + ($overrides[$name] ?? []));
        }
        app(CurrentTenant::class)->set(null);

        return $types;
    }

    public function test_it_sets_the_agreed_values_for_unijaya_only_and_twice_changes_nothing(): void
    {
        $unijaya = Tenant::create(['slug' => 'unijaya-resources-sdn-bhd', 'name' => 'Unijaya Resources Sdn Bhd', 'initials' => 'UR']);
        $other = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        // HR already set Medical by hand: that value stays.
        $u = $this->typesFor($unijaya, ['Medical' => ['service_tiers' => [['years' => 0, 'days' => 16]]]]);
        $o = $this->typesFor($other);

        $this->migration()->up();

        $annual = $u['Annual Leave']->fresh();
        $this->assertSame('0y 15 · 5y 18', $annual->serviceTiersLabel());
        $this->assertSame(7.0, $annual->max_carry_forward);
        $this->assertSame(16.0, $annual->entitlement, 'The flat 2026 figure is left as it was.');
        $this->assertSame('0y 16', $u['Medical']->fresh()->serviceTiersLabel());
        $this->assertSame($annual->id, $u['Emergency']->fresh()->deducts_from_leave_type_id);
        $this->assertSame(3, AuditLog::withoutGlobalScopes()->where('tenant_id', $unijaya->id)->where('source', 'migration')->count());

        foreach ($o as $type) {
            $fresh = $type->fresh();
            $this->assertNull($fresh->service_tiers);
            $this->assertNull($fresh->max_carry_forward);
            $this->assertNull($fresh->deducts_from_leave_type_id);
        }

        $this->migration()->up();
        $this->assertSame(3, AuditLog::withoutGlobalScopes()->where('source', 'migration')->count());

        // Rolling back puts back what it wrote, keeps what HR set, and audits the reversal.
        $this->migration()->down();
        $this->assertNull($u['Annual Leave']->fresh()->service_tiers);
        $this->assertNull($u['Annual Leave']->fresh()->max_carry_forward);
        $this->assertNull($u['Emergency']->fresh()->deducts_from_leave_type_id);
        $this->assertSame('0y 16', $u['Medical']->fresh()->serviceTiersLabel());
        $this->assertSame(3, AuditLog::withoutGlobalScopes()->where('action', 'like', 'Reverted leave rule%')->count());
    }

    public function test_a_type_it_cannot_match_with_certainty_is_left_alone(): void
    {
        $unijaya = Tenant::create(['slug' => 'unijaya-resources-sdn-bhd', 'name' => 'Unijaya Resources Sdn Bhd', 'initials' => 'UR']);
        app(CurrentTenant::class)->set($unijaya);
        $one = LeaveType::create(['name' => 'Annual Leave', 'entitlement' => 16]);
        $two = LeaveType::create(['name' => 'annual leave ', 'entitlement' => 16]);
        $odd = LeaveType::create(['name' => 'Medical Leave', 'entitlement' => 14]);
        app(CurrentTenant::class)->set(null);

        $this->migration()->up();

        // Two types share the Annual name, and "Medical Leave" is not the live name: nothing is guessed.
        foreach ([$one, $two, $odd] as $type) {
            $this->assertNull($type->fresh()->service_tiers);
        }
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('source', 'migration')->count());
    }

    public function test_it_does_nothing_without_the_unijaya_workspace(): void
    {
        $this->typesFor(Tenant::create(['slug' => 'unijaya', 'name' => 'Unijaya Resources', 'initials' => 'UR']));

        $this->migration()->up();

        $this->assertSame(0, LeaveType::withoutGlobalScopes()->whereNotNull('service_tiers')->count());
    }
}
