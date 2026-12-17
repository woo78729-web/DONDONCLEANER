<?php

namespace Tests\Feature\Api;

use App\Models\CleaningProject;
use App\Models\DailySchedule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesScheduleTestData;
use Tests\TestCase;

class CustomerWashReminderApiTest extends TestCase
{
    use CreatesScheduleTestData;
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 16, 10, 0, 0, 'Asia/Taipei'));

        $this->admin = User::query()->create([
            'account' => 'admin1',
            'password' => Hash::make('password123'),
            'name' => '管理員',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->employee = User::query()->create([
            'account' => 'emp1',
            'password' => Hash::make('password123'),
            'name' => '員工',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_due_list_includes_large_jobs_and_tax_ids_after_one_year(): void
    {
        Sanctum::actingAs($this->admin);

        $this->makeSchedule('小客戶', '0911000001', 4, '2025-12-01');
        $this->makeSchedule('大量客戶', '0911000002', 5, '2025-11-01');
        $this->makeSchedule('公司客戶', '0911000003', 2, '2025-10-01', [
            'invoice_tax_id' => '12345678',
            'invoice_title' => '測試有限公司',
            'customer_source' => 'line',
            'service_area' => 'taitung_city',
        ]);
        $this->makeSchedule('剛洗過', '0911000004', 12, '2026-11-20');
        $this->makeSchedule('大量客戶', '0911-000-002', 2, '2026-12-01');

        $project = CleaningProject::query()->create([
            'project_code' => 'P-REMIND',
            'title' => '專案大量',
            'status' => CleaningProject::STATUS_IN_PROGRESS,
            'created_by' => $this->admin->id,
            'customer_name' => '專案客戶',
            'customer_phone' => '0911000005',
            'customer_address' => '高雄市',
            'customer_source' => 'phone',
            'total_ac_units' => 20,
            'ac_units' => 20,
            'cleaning_price' => 20000,
            'planned_start_date' => '2025-08-01',
            'planned_end_date' => '2025-08-02',
        ]);
        $this->makeSchedule('專案客戶', '0911000005', 2, '2025-08-01', [
            'cleaning_project_id' => $project->id,
            'schedule_kind' => CleaningProject::SCHEDULE_KIND_ASSIGNMENT,
        ]);
        $this->makeSchedule('佔位', '0911000006', 30, '2024-01-01', [
            'schedule_kind' => CleaningProject::SCHEDULE_KIND_CALENDAR_BLOCK,
        ]);

        $response = $this->getJson('/api/admin/customer-wash-reminders')->assertOk();
        $items = collect($response->json('data.items'));

        $this->assertSame(2, $response->json('data.due_count'));
        $this->assertNull($items->firstWhere('customer_phone', '0911000001'));
        $this->assertNull($items->firstWhere('customer_phone', '0911000006'));

        $largeRow = $items->firstWhere('customer_key', 'phone:0911000002');
        $this->assertFalse($largeRow['due']);
        $this->assertSame(5, $largeRow['peak_units']);
        $this->assertSame('2026-12-01', $largeRow['last_work_date']);
        $this->assertSame(2, $largeRow['last_units']);
        $this->assertSame('phone', $largeRow['customer_source']);

        $taxRow = $items->firstWhere('customer_key', 'phone:0911000003');
        $this->assertTrue($taxRow['due']);
        $this->assertSame('12345678', $taxRow['invoice_tax_id']);
        $this->assertSame(['有統編'], $taxRow['reasons']);
        $this->assertSame('line', $taxRow['customer_source']);
        $this->assertSame('taitung_city', $taxRow['service_area']);
        $this->assertSame(2, $taxRow['last_units']);

        $recentRow = $items->firstWhere('customer_key', 'phone:0911000004');
        $this->assertFalse($recentRow['due']);
        $this->assertSame('2027-11-20', $recentRow['due_on']);

        $projectRow = $items->firstWhere('customer_key', 'phone:0911000005');
        $this->assertTrue($projectRow['due']);
        $this->assertSame(20, $projectRow['peak_units']);
        $this->assertContains('5台以上', $projectRow['reasons']);

        $this->postJson('/api/admin/customer-wash-reminders/contact', [
            'customer_key' => 'phone:0911000003',
        ])->assertOk()
            ->assertJsonPath('data.due_count', 1);

        $after = collect($this->getJson('/api/admin/customer-wash-reminders')->json('data.items'))
            ->firstWhere('customer_key', 'phone:0911000003');
        $this->assertFalse($after['due']);
        $this->assertSame('2026-12-16', $after['contacted_on']);
        $this->assertSame('2027-12-16', $after['due_on']);

        $this->postJson('/api/admin/customer-wash-reminders/clear', [
            'customer_key' => 'phone:0911000003',
        ])->assertOk();

        $restored = collect($this->getJson('/api/admin/customer-wash-reminders')->json('data.items'))
            ->firstWhere('customer_key', 'phone:0911000003');
        $this->assertTrue($restored['due']);
    }

    public function test_employee_cannot_view_customer_wash_reminders(): void
    {
        Sanctum::actingAs($this->employee);

        $this->getJson('/api/admin/customer-wash-reminders')->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeSchedule(string $name, string $phone, int $units, string $workDate, array $overrides = []): DailySchedule
    {
        return DailySchedule::query()->create($this->scheduleAttributes(array_merge([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'ac_units' => $units,
            'cleaning_price' => $units * 1000,
        ], $overrides)));
    }
}
