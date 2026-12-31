<?php

namespace Tests\Feature\Api;

use App\Models\DailyReport;
use App\Models\DailySchedule;
use App\Models\User;
use App\Support\EmployeeRemittance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesScheduleTestData;
use Tests\TestCase;

class EmployeeReportApiTest extends TestCase
{
    use CreatesScheduleTestData;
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

    public function test_employee_can_get_pending_reports_and_submit_expanded_report(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 4,
            'pricing_lines' => [
                ['ac_units' => 4, 'unit_price' => 1500],
            ],
            'cleaning_price' => 6000,
            'task_details' => '4台1500=6000',
        ]));

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/employee/reports/pending?work_date='.$workDate)
            ->assertOk()
            ->assertJsonPath('data.work_date', $workDate)
            ->assertJsonCount(1, 'data.schedules');

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 3,
            'skip_reason' => '客戶取消 1 台',
            'has_tax' => false,
            'needs_receipt_and_mail' => true,
            'temporary_request' => '加洗濾網',
            'collected_amount' => 4500,
            'paid_to_company' => false,
        ])->assertCreated()
            ->assertJsonPath('data.completed_units', 3)
            ->assertJsonPath('data.skipped_units', 1)
            ->assertJsonPath('data.unit_mismatch', true)
            ->assertJsonPath('data.temporary_postage', 28)
            ->assertJsonPath('data.collected_amount', 4500);

        $this->getJson('/api/employee/reports/history')
            ->assertOk()
            ->assertJsonCount(1, 'data.reports');

        $yearMonth = now()->format('Y-m');

        $this->getJson('/api/employee/reports/summary?year_month='.$yearMonth)
            ->assertOk()
            ->assertJsonPath('data.total_collected', 4500)
            ->assertJsonPath('data.completed_units', 3);
    }

    public function test_employee_can_view_own_settlement_ledger_only(): void
    {
        $other = User::query()->create([
            'account' => 'emp2',
            'password' => Hash::make('password123'),
            'name' => '其他員工',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $workDate = now()->toDateString();
        $yearMonth = now()->format('Y-m');

        $ownSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [
                ['ac_units' => 2, 'unit_price' => 1000],
            ],
            'cleaning_price' => 2000,
            'unit_price' => 1000,
            'task_details' => '2台1000',
        ]));

        DailyReport::query()->create([
            'schedule_id' => $ownSchedule->id,
            'planned_units' => 2,
            'completed_units' => 2,
            'collected_amount' => 2000,
            'paid_to_company' => false,
        ]);

        $otherSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $other->id,
            'work_date' => $workDate,
            'ac_units' => 3,
            'pricing_lines' => [
                ['ac_units' => 3, 'unit_price' => 1000],
            ],
            'cleaning_price' => 3000,
            'unit_price' => 1000,
            'task_details' => '3台1000',
        ]));

        DailyReport::query()->create([
            'schedule_id' => $otherSchedule->id,
            'planned_units' => 3,
            'completed_units' => 3,
            'collected_amount' => 3000,
            'paid_to_company' => false,
        ]);

        Sanctum::actingAs($this->employee);

        $response = $this->getJson('/api/employee/reports/settlement-ledger?year_month='.$yearMonth.'&user_id='.$other->id)
            ->assertOk()
            ->assertJsonPath('data.user_id', $this->employee->id)
            ->assertJsonCount(1, 'data.detail_rows')
            ->assertJsonPath('data.detail_rows.0.user_id', $this->employee->id)
            ->assertJsonPath('data.totals.collect_from_employee', 800);

        $this->assertSame($this->employee->id, $response->json('data.detail_rows.0.user_id'));

        $this->getJson('/api/admin/accounting/settlement-ledger?year_month='.$yearMonth)
            ->assertForbidden();

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/employee/reports/settlement-ledger?year_month='.$yearMonth)
            ->assertForbidden();
    }

    public function test_employee_cannot_resubmit_report(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [
                ['ac_units' => 2, 'unit_price' => 1000],
            ],
            'cleaning_price' => 2000,
            'task_details' => '2台1000=2000',
        ]));

        Sanctum::actingAs($this->employee);

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 2,
            'collected_amount' => 2000,
        ])->assertCreated();

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 2,
            'collected_amount' => 2000,
        ])->assertStatus(400)
            ->assertJsonPath('message', '此班表已有回報紀錄，如需調整請聯絡管理員');
    }

    public function test_employee_report_with_taxable_pricing_line_applies_surcharge(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 3,
            'pricing_lines' => [
                ['ac_units' => 3, 'unit_price' => 1500],
            ],
            'cleaning_price' => 4500,
            'task_details' => '3台1500=4500',
        ]));

        Sanctum::actingAs($this->employee);

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 2,
            'skip_reason' => '少洗一台',
            'has_tax' => false,
            'collected_amount' => 3150,
            'pricing_lines' => [
                [
                    'ac_units' => 2,
                    'unit_price' => 1500,
                    'is_taxable' => true,
                    'invoice_type' => 'none',
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.completed_units', 2)
            ->assertJsonPath('data.collected_amount', 3150)
            ->assertJsonPath('data.has_tax', true)
            ->assertJsonPath('data.unit_mismatch', true);
    }

    public function test_admin_can_update_employee_report(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [
                ['ac_units' => 2, 'unit_price' => 1000],
            ],
            'cleaning_price' => 2000,
            'task_details' => '2台1000=2000',
        ]));

        Sanctum::actingAs($this->employee);

        $reportId = $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 2,
            'collected_amount' => 2000,
        ])->json('data.id');

        Sanctum::actingAs($this->admin);

        $this->patchJson('/api/admin/reports/'.$reportId, [
            'completed_units' => 1,
            'skip_reason' => '現場少一台',
            'collected_amount' => 1000,
        ])->assertOk()
            ->assertJsonPath('data.completed_units', 1)
            ->assertJsonPath('data.skipped_units', 1)
            ->assertJsonPath('data.unit_mismatch', true);

        $schedule->refresh();

        $this->assertSame(1, (int) $schedule->ac_units);
        $this->assertSame(1000, (int) $schedule->cleaning_price);
    }

    public function test_unit_change_keeps_the_new_unit_price_for_company_share(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 3,
            'unit_price' => 1000,
            'pricing_lines' => [
                ['ac_units' => 3, 'unit_price' => 1000],
            ],
            'cleaning_price' => 3000,
            'task_details' => '3台1000=3000',
        ]));

        Sanctum::actingAs($this->employee);

        $reportId = $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 3,
            'collected_amount' => 3000,
        ])->json('data.id');

        Sanctum::actingAs($this->admin);

        $this->patchJson('/api/admin/reports/'.$reportId, [
            'completed_units' => 2,
            'collected_amount' => 2600,
            'pricing_lines' => [
                ['ac_units' => 2, 'unit_price' => 1300],
            ],
        ])->assertOk()
            ->assertJsonPath('data.completed_units', 2);

        $schedule->refresh();

        $this->assertSame(2, (int) $schedule->ac_units);
        $this->assertSame(1300, (int) $schedule->unit_price);
        $this->assertSame(2600, (int) $schedule->cleaning_price);
        $this->assertSame(1300, (int) $schedule->pricing_lines[0]['unit_price']);
        $this->assertSame(2, (int) $schedule->pricing_lines[0]['ac_units']);
        $this->assertStringContainsString('1300', (string) $schedule->task_details);

        $summary = EmployeeRemittance::summarizeReport(
            $schedule->pricing_lines,
            2,
            2,
            false,
            false,
        );

        $this->assertSame(1000, $summary['company_share_due']);
        $this->assertSame(2, EmployeeRemittance::tierUnitCounts($schedule->pricing_lines)[1300]);
        $this->assertSame(0, EmployeeRemittance::tierUnitCounts($schedule->pricing_lines)[1000]);
    }

    public function test_employee_report_can_change_unit_count_and_unit_price(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 3,
            'unit_price' => 1000,
            'pricing_lines' => [
                ['ac_units' => 3, 'unit_price' => 1000],
            ],
            'cleaning_price' => 3000,
            'task_details' => '3台1000=3000',
        ]));

        Sanctum::actingAs($this->employee);

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 2,
            'collected_amount' => 2600,
            'skip_reason' => '現場改成兩台 1300',
            'pricing_lines' => [
                ['ac_units' => 2, 'unit_price' => 1300],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.completed_units', 2);

        $schedule->refresh();

        $this->assertSame(2, (int) $schedule->ac_units);
        $this->assertSame(1300, (int) $schedule->unit_price);
        $this->assertSame(2600, (int) $schedule->cleaning_price);
        $this->assertSame(1300, (int) $schedule->pricing_lines[0]['unit_price']);

        $summary = EmployeeRemittance::summarizeReport(
            $schedule->pricing_lines,
            2,
            2,
            false,
            false,
        );

        $this->assertSame(1000, $summary['company_share_due']);
    }

    public function test_employee_can_change_unit_price_without_changing_unit_count(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 3,
            'unit_price' => 1000,
            'pricing_lines' => [
                ['ac_units' => 3, 'unit_price' => 1000],
            ],
            'cleaning_price' => 3000,
            'task_details' => '3台1000=3000',
        ]));

        Sanctum::actingAs($this->employee);

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 3,
            'collected_amount' => 3900,
            'pricing_lines' => [
                ['ac_units' => 3, 'unit_price' => 1300],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.unit_mismatch', false);

        $schedule->refresh();

        $this->assertSame(3, (int) $schedule->ac_units);
        $this->assertSame(1300, (int) $schedule->unit_price);
        $this->assertSame(3900, (int) $schedule->cleaning_price);

        $summary = EmployeeRemittance::summarizeReport(
            $schedule->pricing_lines,
            3,
            3,
            false,
            false,
        );

        $this->assertSame(1500, $summary['company_share_due']);
    }

    public function test_admin_can_update_report_with_more_units_than_planned(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 10,
            'pricing_lines' => [
                ['ac_units' => 10, 'unit_price' => 1000],
            ],
            'cleaning_price' => 10000,
            'task_details' => '10台1000=10000',
        ]));

        Sanctum::actingAs($this->employee);

        $reportId = $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 10,
            'collected_amount' => 10000,
        ])->json('data.id');

        Sanctum::actingAs($this->admin);

        $this->patchJson('/api/admin/reports/'.$reportId, [
            'completed_units' => 11,
            'collected_amount' => 11000,
        ])->assertOk()
            ->assertJsonPath('data.completed_units', 11)
            ->assertJsonPath('data.planned_units', 11)
            ->assertJsonPath('data.unit_mismatch', false);

        $schedule->refresh();

        $this->assertSame(11, (int) $schedule->ac_units);
        $this->assertSame(11000, (int) $schedule->cleaning_price);
    }

    public function test_employee_can_report_more_than_planned_units_with_reason(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 5,
            'pricing_lines' => [
                ['ac_units' => 5, 'unit_price' => 1500],
            ],
            'cleaning_price' => 7500,
            'task_details' => '5台1500=7500',
        ]));

        Sanctum::actingAs($this->employee);

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 6,
            'skip_reason' => '客戶臨時加一台',
            'collected_amount' => 9000,
        ])->assertCreated()
            ->assertJsonPath('data.completed_units', 6)
            ->assertJsonPath('data.planned_units', 5)
            ->assertJsonPath('data.unit_mismatch', true)
            ->assertJsonPath('data.skip_reason', '客戶臨時加一台');

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/reports/unit-change-alerts')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.completed_units', 6);
    }

    public function test_employee_cannot_report_unit_mismatch_without_reason(): void
    {
        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'ac_units' => 5,
            'pricing_lines' => [
                ['ac_units' => 5, 'unit_price' => 1500],
            ],
            'cleaning_price' => 7500,
            'task_details' => '5台1500=7500',
        ]));

        Sanctum::actingAs($this->employee);

        $this->postJson('/api/employee/reports', [
            'schedule_id' => $schedule->id,
            'completed_units' => 6,
            'collected_amount' => 9000,
        ])->assertStatus(422)
            ->assertJsonPath('message', '台數異動需填寫原因');
    }

    public function test_employee_can_get_tomorrow_schedules(): void
    {
        $tomorrow = now()->addDay()->toDateString();

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $tomorrow,
        ]));

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/employee/schedules?view=tomorrow')
            ->assertOk()
            ->assertJsonPath('data.work_date', $tomorrow)
            ->assertJsonCount(1, 'data.schedules');
    }

    public function test_employee_can_get_today_schedules(): void
    {
        $today = now()->toDateString();

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $today,
        ]));

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/employee/schedules?view=today')
            ->assertOk()
            ->assertJsonPath('data.work_date', $today)
            ->assertJsonCount(1, 'data.schedules');
    }

    public function test_today_schedules_pin_overdue_unreported_from_past_dates(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-07-06 09:00:00'));

        $pastDate = '2026-07-05';

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $pastDate,
            'start_time' => '14:00',
            'end_time' => '15:00',
            'customer_name' => '過期客戶',
        ]));

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => '2026-07-06',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'customer_name' => '今日客戶',
        ]));

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/employee/schedules?view=today')
            ->assertOk()
            ->assertJsonCount(2, 'data.schedules')
            ->assertJsonPath('data.overdue_unreported_count', 1)
            ->assertJsonPath('data.schedules.0.customer_name', '過期客戶')
            ->assertJsonPath('data.schedules.0.is_overdue_unreported', true)
            ->assertJsonPath('data.schedules.1.customer_name', '今日客戶')
            ->assertJsonPath('data.schedules.1.is_overdue_unreported', false);
    }

    public function test_pending_reports_pin_overdue_unreported_from_other_dates(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-07-06 09:00:00'));

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => '2026-07-05',
            'start_time' => '09:00',
            'end_time' => '10:00',
            'customer_name' => '過期客戶',
        ]));

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => '2026-07-06',
            'start_time' => '14:00',
            'end_time' => '15:00',
            'customer_name' => '今日客戶',
        ]));

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/employee/reports/pending?work_date=2026-07-06')
            ->assertOk()
            ->assertJsonCount(2, 'data.schedules')
            ->assertJsonPath('data.overdue_unreported_count', 1)
            ->assertJsonPath('data.schedules.0.customer_name', '過期客戶')
            ->assertJsonPath('data.schedules.1.customer_name', '今日客戶');
    }

    public function test_calendar_block_without_report_is_not_overdue(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-07-06 09:00:00'));

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => '2026-06-05',
            'start_time' => '09:00',
            'end_time' => '21:00',
            'customer_name' => '專案占位',
            'schedule_kind' => \App\Models\CleaningProject::SCHEDULE_KIND_CALENDAR_BLOCK,
            'ac_units' => 0,
            'cleaning_price' => 0,
        ]));

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/employee/schedules?view=today')
            ->assertOk()
            ->assertJsonPath('data.overdue_unreported_count', 0);
    }

    public function test_employee_schedule_range_is_capped_at_tomorrow(): void
    {
        $tomorrow = now()->addDay()->toDateString();
        $future = now()->addDays(3)->toDateString();

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $tomorrow,
        ]));

        Sanctum::actingAs($this->employee);

        $this->getJson('/api/employee/schedules?date_from='.$tomorrow.'&date_to='.$future)
            ->assertOk()
            ->assertJsonPath('data.date_range.to', $tomorrow)
            ->assertJsonCount(1, 'data.schedules');
    }
}
