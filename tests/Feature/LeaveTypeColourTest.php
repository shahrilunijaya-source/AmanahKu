<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A type named as on live ("Annual Leave", "Sick", "Hospitalisation") keeps its colour and
 * icon on Cuti saya and in the type reference list; a company's own type stays neutral grey.
 */
class LeaveTypeColourTest extends TestCase
{
    use RefreshDatabase;

    private const ICONS = [
        'annual' => '<circle cx="12" cy="12" r="4"/>',
        'medical' => '<path d="M12 6v12M6 12h12"/>',
        'hospitalization' => '<path d="M3 7v11M3 18h18',
        'plain' => '<path d="M7 3.5h6.5L18 8v12.5H7zM13.5 3.5V8H18"/>',
    ];

    /** @var array<string, array{0: string, 1: string}> accent, tint */
    private const COLOURS = [
        'annual' => ['#2f8f5b', '#e7f4ec'],
        'medical' => ['#2d6fb3', '#e7f0f9'],
        'hospitalization' => ['#2d6fb3', '#e7f0f9'],
        'plain' => ['#8a8f98', '#eef0f2'],
    ];

    private string $html;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-29 09:00:00');

        $tenant = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'initials' => 'AC']);
        $user = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => Hash::make('password')]);
        $user->tenants()->attach($tenant->id, ['role' => 'employee']);
        $staff = Employee::create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id,
            'name' => 'Staff', 'status' => 'active', 'workload' => 'green', 'joined_at' => '2024-03-01',
        ]);

        foreach (['Annual Leave', 'Medical Leave', 'Sick', 'Hospitalisation', 'Birthday Leave'] as $name) {
            $type = LeaveType::create(['tenant_id' => $tenant->id, 'name' => $name, 'entitlement' => 10]);
            LeaveBalance::create(['employee_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => 2026, 'balance' => 10]);
        }

        $this->html = $this->actingAs($user)->withSession(['current_tenant' => $tenant->id])
            ->get('/app/leave?tab=mine')->assertOk()->getContent();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function types(): array
    {
        return [
            'Annual Leave' => ['Annual Leave', 'Annual', 'annual'],
            'Medical Leave' => ['Medical Leave', 'Medical', 'medical'],
            'Sick' => ['Sick', 'Sick', 'medical'],
            'Hospitalisation' => ['Hospitalisation', 'Hospitalisation', 'hospitalization'],
            'company type' => ['Birthday Leave', 'Birthday', 'plain'],
        ];
    }

    /** The piece of $html from one $marker to the next that contains $needle. */
    private function block(string $marker, string $needle): string
    {
        $found = collect(explode($marker, $this->html))->skip(1)->first(fn (string $b) => str_contains($b, $needle));
        $this->assertNotNull($found, "No block with {$needle}");

        return $found;
    }

    #[DataProvider('types')]
    public function test_balance_line_has_the_type_colour_and_icon(string $name, string $bare, string $kind): void
    {
        $line = $this->block('class="uj-lv-led" ', ">{$bare} 2026</span>");

        $this->assertStringStartsWith('style="--acc:'.self::COLOURS[$kind][0].';"', $line);
        $this->assertStringContainsString('background:'.self::COLOURS[$kind][1].';', $line);
        $this->assertStringContainsString(self::ICONS[$kind], $line);
    }

    #[DataProvider('types')]
    public function test_reference_list_has_the_type_colour_and_icon(string $name, string $bare, string $kind): void
    {
        $item = $this->block('class="uj-card uj-lv-ref-i"', "<span class=\"uj-lv-ref-n\">{$name}</span>");

        $this->assertStringContainsString('class="uj-lv-ref-ico" style="background:'.self::COLOURS[$kind][1].';"', $item);
        $this->assertStringContainsString('stroke="'.self::COLOURS[$kind][0].'"', $item);
        $this->assertStringContainsString(self::ICONS[$kind], $item);
    }

    public function test_slug_maps_live_spellings_and_keeps_company_types(): void
    {
        $this->assertSame('annual', LeaveType::slug('Annual Leave'));
        $this->assertSame('medical', LeaveType::slug('Sick Leave'));
        $this->assertSame('hospitalization', LeaveType::slug('Hospitalisation'));
        $this->assertSame('birthday', LeaveType::slug('Birthday Leave'));
        $this->assertSame('Cuti sakit', LeaveType::malayName('Sick'));
    }
}
