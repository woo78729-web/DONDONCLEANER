<?php

namespace Tests\Feature\Api;

use App\Models\DailyReport;
use App\Models\DailySchedule;
use App\Models\User;
use App\Support\EmployeeReportSupport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesScheduleTestData;
use Tests\TestCase;

class MailPostageMergeTest extends TestCase
{
    use CreatesScheduleTestData;
    use RefreshDatabase;

    public function test_same_day_same_recipient_only_charges_postage_once(): void
    {
        $employee = User::query()->create([
            'account' => 'emp-mail',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $workDate = now()->toDateString();

        $firstSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [['ac_units' => 2, 'unit_price' => 1000]],
            'cleaning_price' => 2000,
            'task_details' => '2台1000=2000',
            'customer_name' => 'Ching Chem',
            'customer_phone' => '0979518775',
            'invoice_title' => '鴻庭不動產仲介有限公司',
            'needs_mail' => true,
        ]));

        $secondSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [['ac_units' => 2, 'unit_price' => 1000]],
            'cleaning_price' => 2000,
            'task_details' => '2台1000=2000',
            'customer_name' => 'Ching Chem',
            'customer_phone' => '0979518775',
            'invoice_title' => '鴻庭不動產仲介有限公司',
            'needs_mail' => true,
        ]));

        $firstPayload = EmployeeReportSupport::buildFromSchedule($firstSchedule, [
            'completed_units' => 2,
            'needs_receipt_and_mail' => true,
            'collected_amount' => 2000,
        ]);

        EmployeeReportSupport::createFromSchedule($firstSchedule, [
            'completed_units' => 2,
            'needs_receipt_and_mail' => true,
            'collected_amount' => 2000,
        ]);

        $secondPayload = EmployeeReportSupport::buildFromSchedule($secondSchedule, [
            'completed_units' => 2,
            'needs_receipt_and_mail' => true,
            'collected_amount' => 2000,
        ]);

        $this->assertSame(28, $firstPayload['temporary_postage']);
        $this->assertSame(0, $secondPayload['temporary_postage']);
    }

    public function test_different_recipients_on_same_day_each_charge_postage(): void
    {
        $employee = User::query()->create([
            'account' => 'emp-mail2',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $workDate = now()->toDateString();

        $firstSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [['ac_units' => 2, 'unit_price' => 1000]],
            'cleaning_price' => 2000,
            'task_details' => '2台1000=2000',
            'customer_name' => 'Ching Chem',
            'customer_phone' => '0979518775',
            'invoice_title' => '鴻庭不動產仲介有限公司',
            'needs_mail' => true,
        ]));

        $secondSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [['ac_units' => 2, 'unit_price' => 1000]],
            'cleaning_price' => 2000,
            'task_details' => '2台1000=2000',
            'customer_name' => 'Ching Chem',
            'customer_phone' => '0911222333',
            'invoice_title' => '陳瑋誼',
            'needs_mail' => true,
        ]));

        DailyReport::query()->create([
            'schedule_id' => $firstSchedule->id,
            ...collect(EmployeeReportSupport::buildFromSchedule($firstSchedule, [
                'completed_units' => 2,
                'needs_receipt_and_mail' => true,
                'collected_amount' => 2000,
            ]))->only([
                'planned_units',
                'completed_units',
                'skipped_units',
                'skip_reason',
                'unit_mismatch',
                'has_tax',
                'needs_invoice_and_mail',
                'needs_receipt_and_mail',
                'temporary_request',
                'temporary_postage',
                'report_invoice_tax_cost',
                'collected_amount',
                'paid_to_company',
            ])->all(),
        ]);

        $secondPayload = EmployeeReportSupport::buildFromSchedule($secondSchedule, [
            'completed_units' => 2,
            'needs_receipt_and_mail' => true,
            'collected_amount' => 2000,
        ]);

        $this->assertSame(28, $secondPayload['temporary_postage']);
    }

    public function test_pending_mail_tracking_merges_same_recipient_rows(): void
    {
        $admin = User::query()->create([
            'account' => 'admin-mail',
            'password' => Hash::make('password123'),
            'name' => '管理員',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $employee = User::query()->create([
            'account' => 'emp-mail3',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $workDate = now()->toDateString();

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'ac_units' => 2,
            'pricing_lines' => [['ac_units' => 2, 'unit_price' => 1000]],
            'cleaning_price' => 2000,
            'task_details' => '2台1000=2000',
            'customer_name' => 'Ching Chem',
            'customer_phone' => '0979518775',
            'invoice_title' => '鴻庭不動產仲介有限公司',
            'needs_invoice' => true,
            'needs_mail' => true,
        ]));

        DailyReport::query()->create([
            'schedule_id' => $schedule->id,
            'needs_receipt_and_mail' => true,
            'planned_units' => 2,
            'completed_units' => 2,
            'skipped_units' => 0,
            'unit_mismatch' => false,
            'has_tax' => false,
            'needs_invoice_and_mail' => false,
            'temporary_postage' => 28,
            'collected_amount' => 2000,
            'paid_to_company' => false,
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/mail-tracking')->assertOk();

        $this->assertCount(0, $response->json('data.pending.schedules'));
        $this->assertCount(1, $response->json('data.pending.reports'));
    }

    public function test_same_customer_different_addresses_on_same_day_only_charge_postage_once(): void
    {
        $employee = User::query()->create([
            'account' => 'emp-multi',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $workDate = now()->toDateString();

        $firstSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'ac_units' => 3,
            'pricing_lines' => [['ac_units' => 3, 'unit_price' => 1000]],
            'cleaning_price' => 3000,
            'task_details' => '3台1000=3000',
            'customer_name' => 'Ching Chem',
            'customer_phone' => '0979518775',
            'customer_address' => '950臺東市地址一號',
            'needs_invoice' => true,
        ]));

        $secondSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => $workDate,
            'ac_units' => 4,
            'pricing_lines' => [['ac_units' => 4, 'unit_price' => 1000]],
            'cleaning_price' => 4000,
            'task_details' => '4台1000=4000',
            'customer_name' => 'Ching Chem',
            'customer_phone' => '0979518775',
            'customer_address' => '950臺東市地址二號',
            'needs_invoice' => true,
        ]));

        $firstPayload = EmployeeReportSupport::buildFromSchedule($firstSchedule, [
            'completed_units' => 3,
            'collected_amount' => 3000,
        ]);

        EmployeeReportSupport::createFromSchedule($firstSchedule, [
            'completed_units' => 3,
            'collected_amount' => 3000,
        ]);

        $secondPayload = EmployeeReportSupport::buildFromSchedule($secondSchedule, [
            'completed_units' => 4,
            'collected_amount' => 4000,
        ]);

        $this->assertSame(28, $firstPayload['temporary_postage']);
        $this->assertSame(0, $secondPayload['temporary_postage']);
    }

    public function test_cross_day_mail_merge_only_charges_postage_once(): void
    {
        $admin = User::query()->create([
            'account' => 'admin-merge',
            'password' => Hash::make('password123'),
            'name' => '管理員',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $employee = User::query()->create([
            'account' => 'emp-merge',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $firstSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => now()->subDay()->toDateString(),
            'customer_phone' => '0911222333',
            'ac_units' => 2,
            'pricing_lines' => [['ac_units' => 2, 'unit_price' => 1500]],
            'cleaning_price' => 3000,
            'task_details' => '2台1500=3000',
            'needs_invoice' => true,
        ]));

        $secondSchedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => now()->toDateString(),
            'customer_phone' => '0911222333',
            'ac_units' => 2,
            'pricing_lines' => [['ac_units' => 2, 'unit_price' => 1500]],
            'cleaning_price' => 3000,
            'task_details' => '2台1500=3000',
            'needs_invoice' => true,
        ]));

        EmployeeReportSupport::createFromSchedule($firstSchedule, [
            'completed_units' => 2,
            'needs_invoice_and_mail' => true,
            'collected_amount' => 3000,
        ]);

        EmployeeReportSupport::createFromSchedule($secondSchedule, [
            'completed_units' => 2,
            'needs_invoice_and_mail' => true,
            'collected_amount' => 3000,
        ]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/mail-tracking/merge', [
            'schedule_ids' => [$firstSchedule->id, $secondSchedule->id],
        ])->assertOk();

        $firstSchedule->refresh();
        $secondSchedule->refresh();

        $this->assertNotNull($firstSchedule->mail_merge_group_id);
        $this->assertSame($firstSchedule->mail_merge_group_id, $secondSchedule->mail_merge_group_id);

        $firstReport = $firstSchedule->dailyReport()->firstOrFail();
        $secondReport = $secondSchedule->dailyReport()->firstOrFail();

        $this->assertSame(28, (int) $firstReport->temporary_postage);
        $this->assertSame(0, (int) $secondReport->temporary_postage);
    }

    public function test_editing_schedule_updates_postage_and_can_drop_customer_tax(): void
    {
        $admin = User::query()->create([
            'account' => 'admin-postage',
            'password' => Hash::make('password123'),
            'name' => '管理員',
            'role' => 'admin',
            'is_active' => true,
        ]);
        $employee = User::query()->create([
            'account' => 'emp-postage-edit',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => now()->toDateString(),
            'ac_units' => 2,
            'unit_price' => 1500,
            'pricing_lines' => [[
                'ac_units' => 2,
                'unit_price' => 1500,
                'invoice_type' => 'triplicate',
                'invoice_title' => '測試公司',
                'invoice_tax_id' => '12345678',
                'charge_customer_tax' => true,
            ]],
            'cleaning_price' => 3150,
            'needs_invoice' => true,
            'needs_mail' => true,
            'mail_recipient' => '測試公司',
            'mail_phone' => '0912000000',
            'mail_address' => '高雄市',
            'invoice_title' => '測試公司',
            'invoice_tax_id' => '12345678',
        ]));

        $report = DailyReport::query()->create([
            'schedule_id' => $schedule->id,
            'completed_units' => 2,
            'collected_amount' => 3150,
            'needs_invoice_and_mail' => true,
            'temporary_postage' => 28,
            'invoice_sent' => false,
        ]);

        Sanctum::actingAs($admin);

        $this->patchJson('/api/admin/schedules/'.$schedule->id, [
            'needs_mail' => true,
            'pricing_lines' => [[
                'ac_units' => 2,
                'unit_price' => 1500,
                'invoice_type' => 'duplicate',
                'charge_customer_tax' => false,
            ]],
        ])->assertOk()
            ->assertJsonPath('data.cleaning_price', 3000);

        $report->refresh();
        $this->assertSame(3000, (int) $report->collected_amount);
        $this->assertSame(28, (int) $report->temporary_postage);

        $this->patchJson('/api/admin/schedules/'.$schedule->id, [
            'needs_mail' => false,
            'needs_invoice' => false,
            'pricing_lines' => [[
                'ac_units' => 2,
                'unit_price' => 1500,
                'invoice_type' => 'none',
                'charge_customer_tax' => false,
            ]],
        ])->assertOk()
            ->assertJsonPath('data.needs_mail', false);

        $this->assertNotNull(DailySchedule::query()->find($schedule->id));
        $report->refresh();
        $this->assertSame(0, (int) $report->temporary_postage);
        $this->assertFalse((bool) $report->needs_invoice_and_mail);
    }

    public function test_same_address_different_phone_can_merge_and_pickup_has_no_postage(): void
    {
        $admin = User::query()->create([
            'account' => 'admin-pickup',
            'password' => Hash::make('password123'),
            'name' => '管理員',
            'role' => 'admin',
            'is_active' => true,
        ]);
        $employee = User::query()->create([
            'account' => 'emp-pickup',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $first = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => now()->subDay()->toDateString(),
            'customer_phone' => '0911000111',
            'mail_phone' => '0911000111',
            'customer_address' => '台東市同一戶',
            'mail_address' => '台東市同一戶',
            'needs_mail' => true,
            'needs_invoice' => true,
        ]));
        $second = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => now()->toDateString(),
            'customer_phone' => '0922000222',
            'mail_phone' => '0922000222',
            'customer_address' => '台東市同一戶',
            'mail_address' => '台東市同一戶',
            'needs_mail' => true,
            'needs_invoice' => true,
        ]));

        EmployeeReportSupport::createFromSchedule($first, [
            'completed_units' => 11,
            'needs_invoice_and_mail' => true,
            'collected_amount' => 11000,
        ]);
        EmployeeReportSupport::createFromSchedule($second, [
            'completed_units' => 11,
            'needs_invoice_and_mail' => true,
            'collected_amount' => 11000,
        ]);

        Sanctum::actingAs($admin);
        $this->postJson('/api/admin/mail-tracking/merge', [
            'schedule_ids' => [$first->id, $second->id],
        ])->assertOk();

        $this->assertSame(28, (int) $first->dailyReport()->firstOrFail()->temporary_postage);
        $this->assertSame(0, (int) $second->dailyReport()->firstOrFail()->temporary_postage);

        $pickup = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => now()->toDateString(),
            'customer_phone' => '0933000333',
            'needs_mail' => true,
            'mail_pickup' => true,
            'needs_receipt' => true,
        ]));
        $pickupReport = EmployeeReportSupport::createFromSchedule($pickup, [
            'completed_units' => 11,
            'needs_receipt_and_mail' => true,
            'collected_amount' => 11000,
        ]);
        $this->assertSame(0, (int) $pickupReport->temporary_postage);

        $this->patchJson('/api/admin/schedules/'.$pickup->id.'/mail-tracking', [
            'mail_pickup' => true,
            'invoice_sent' => true,
            'mailed_at' => now()->toDateString(),
        ])->assertOk();
        $this->patchJson('/api/admin/schedules/'.$first->id.'/mail-tracking', [
            'invoice_sent' => true,
            'mailed_at' => now()->toDateString(),
        ])->assertOk();
        $this->patchJson('/api/admin/schedules/'.$second->id.'/mail-tracking', [
            'invoice_sent' => true,
            'mailed_at' => now()->toDateString(),
        ])->assertOk();

        $month = now()->format('Y-m');
        $this->getJson('/api/admin/mail-tracking?year_month='.$month)
            ->assertOk()
            ->assertJsonPath('data.totals.schedule_postage_count', 1);
    }

    public function test_marking_pickup_completes_pending_mail_without_postage(): void
    {
        $admin = User::query()->create([
            'account' => 'admin-pickup',
            'password' => Hash::make('password123'),
            'name' => '管理員',
            'role' => 'admin',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);
        $employee = User::query()->create([
            'account' => 'emp-pickup',
            'password' => Hash::make('password123'),
            'name' => '師傅',
            'role' => 'employee',
            'is_active' => true,
            'rules_accepted_at' => now(),
            'must_change_password' => false,
        ]);

        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $employee->id,
            'work_date' => now()->toDateString(),
            'needs_mail' => true,
            'needs_invoice' => true,
            'mail_recipient' => '自取客戶',
            'mail_phone' => '0912345678',
            'mail_address' => '台北市信義區市府路1號',
        ]));

        EmployeeReportSupport::createFromSchedule($schedule, [
            'completed_units' => 11,
            'needs_invoice_and_mail' => true,
            'collected_amount' => 11000,
        ]);

        Sanctum::actingAs($admin);

        $month = now()->format('Y-m');
        $pendingBefore = $this->getJson('/api/admin/mail-tracking?year_month='.$month)->assertOk();
        $this->assertTrue(
            collect($pendingBefore->json('data.pending.reports'))
                ->contains(fn (array $row) => (int) ($row['daily_schedule']['id'] ?? 0) === $schedule->id)
            || collect($pendingBefore->json('data.pending.schedules'))
                ->contains(fn (array $row) => (int) $row['id'] === $schedule->id)
        );

        $this->patchJson('/api/admin/schedules/'.$schedule->id.'/mail-tracking', [
            'mail_pickup' => true,
            'invoice_sent' => true,
            'mailed_at' => now()->toDateString(),
        ])->assertOk();

        $schedule->refresh();
        $this->assertTrue((bool) $schedule->mail_pickup);
        $this->assertTrue((bool) $schedule->invoice_sent);

        $tracking = $this->getJson('/api/admin/mail-tracking?year_month='.$month)->assertOk();
        $this->assertFalse(
            collect($tracking->json('data.pending.reports'))
                ->contains(fn (array $row) => (int) ($row['daily_schedule']['id'] ?? 0) === $schedule->id)
        );
        $this->assertFalse(
            collect($tracking->json('data.pending.schedules'))
                ->contains(fn (array $row) => (int) $row['id'] === $schedule->id)
        );
        $tracking->assertJsonPath('data.totals.schedule_postage_count', 0);
    }
}
