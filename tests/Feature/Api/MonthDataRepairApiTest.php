<?php

namespace Tests\Feature\Api;

use App\Models\CleaningProject;
use App\Models\DailyReport;
use App\Models\DailySchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonthDataRepairApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->create([
            'account' => 'admin1',
            'password' => Hash::make('password123'),
            'name' => '管理員',
            'role' => 'admin',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $this->employee = User::query()->create([
            'account' => 'emp1',
            'password' => Hash::make('password123'),
            'name' => '員工一',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);
    }

    public function test_preview_does_not_write_and_apply_repairs_duplicate_settlement_units(): void
    {
        Sanctum::actingAs($this->admin);

        $employeeTwo = User::query()->create([
            'account' => 'emp-repair-2',
            'password' => Hash::make('password123'),
            'name' => '員工二',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $start = now()->subDays(3)->toDateString();
        $end = now()->subDays(2)->toDateString();
        $yearMonth = now()->subDays(3)->format('Y-m');

        $projectId = $this->postJson('/api/admin/projects', [
            'employee_ids' => [$this->employee->id, $employeeTwo->id],
            'planned_start_date' => $start,
            'planned_end_date' => $end,
            'customer_name' => '測試客戶',
            'customer_phone' => '0912345678',
            'customer_address' => '台東市',
            'customer_source' => 'phone',
            'expects_company_remittance' => true,
            'pricing_lines' => [
                ['ac_units' => 40, 'unit_price' => 1300],
            ],
        ])->assertCreated()->json('data.id');

        $this->patchJson('/api/admin/projects/'.$projectId.'/assignments', [
            'assignments' => [
                ['user_id' => $this->employee->id, 'assigned_units' => 23],
                ['user_id' => $employeeTwo->id, 'assigned_units' => 19],
            ],
        ])->assertOk();

        $duplicate = DailySchedule::query()->create([
            'cleaning_project_id' => $projectId,
            'schedule_kind' => CleaningProject::SCHEDULE_KIND_ASSIGNMENT,
            'user_id' => $employeeTwo->id,
            'work_date' => $start,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'customer_name' => '測試客戶',
            'customer_phone' => '0912345678',
            'customer_address' => '台東市',
            'customer_source' => 'phone',
            'pricing_lines' => [['ac_units' => 23, 'unit_price' => 1300]],
            'units_allocated' => 23,
            'ac_units' => 23,
            'unit_price' => 1300,
            'cleaning_price' => 29900,
            'task_details' => '23台',
        ]);

        DailyReport::query()->create([
            'schedule_id' => $duplicate->id,
            'planned_units' => 23,
            'completed_units' => 23,
            'skipped_units' => 0,
            'collected_amount' => 29900,
            'paid_to_company' => true,
        ]);

        $project = CleaningProject::query()->findOrFail($projectId);
        $project->total_ac_units = 65;
        $project->ac_units = 65;
        $project->save();

        $preview = $this->getJson('/api/admin/data-repair?year_month='.$yearMonth)
            ->assertOk()
            ->assertJsonPath('data.dry_run', true)
            ->json('data');

        $this->assertGreaterThan(0, $preview['issue_count']);
        $this->assertSame(65, (int) CleaningProject::query()->findOrFail($projectId)->total_ac_units);
        $this->assertSame(3, DailySchedule::query()
            ->where('cleaning_project_id', $projectId)
            ->where('schedule_kind', CleaningProject::SCHEDULE_KIND_ASSIGNMENT)
            ->count());

        $this->postJson('/api/admin/data-repair', [
            'year_month' => $yearMonth,
        ])->assertOk()
            ->assertJsonPath('data.dry_run', false);

        $project = CleaningProject::query()->findOrFail($projectId);
        $this->assertSame(42, (int) $project->total_ac_units);
        $this->assertSame(2, DailySchedule::query()
            ->where('cleaning_project_id', $projectId)
            ->where('schedule_kind', CleaningProject::SCHEDULE_KIND_ASSIGNMENT)
            ->count());
        $this->assertEqualsCanonicalizing(
            [23, 19],
            $project->employees()->get()->map(fn (User $user) => (int) $user->pivot->assigned_units)->all(),
        );
        $this->assertEqualsCanonicalizing(
            [23, 19],
            DailySchedule::query()
                ->where('cleaning_project_id', $projectId)
                ->where('schedule_kind', CleaningProject::SCHEDULE_KIND_ASSIGNMENT)
                ->with('dailyReport')
                ->get()
                ->map(fn (DailySchedule $schedule) => (int) $schedule->dailyReport?->completed_units)
                ->all(),
        );
    }

    public function test_customer_service_cannot_run_month_repair(): void
    {
        $customerService = User::query()->create([
            'account' => 'cs-repair',
            'password' => Hash::make('password123'),
            'name' => '客服',
            'role' => 'customer_service',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        Sanctum::actingAs($customerService);

        $this->getJson('/api/admin/data-repair')->assertForbidden();
        $this->postJson('/api/admin/data-repair', [
            'year_month' => now()->format('Y-m'),
        ])->assertForbidden();
    }
}
