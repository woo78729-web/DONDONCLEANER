<?php

namespace Tests\Feature\Api;

use App\Models\DailyReport;
use App\Models\DailySchedule;
use App\Models\User;
use App\Support\CompanyRemittanceSupport;
use App\Support\OfficeReminderPushSupport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesScheduleTestData;
use Tests\TestCase;

class OfficeReminderApiTest extends TestCase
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
            'line_user_id' => 'Uadminline',
            'receives_office_reminders' => true,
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

    public function test_only_checked_accounts_receive_line_reminders(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-26 09:00:00', 'Asia/Taipei'));

        config([
            'services.line.channel_access_token' => 'test-token',
            'services.cron.secret' => 'cron-secret',
        ]);

        Http::fake([
            'https://api.line.me/v2/bot/message/push' => Http::response(['sent' => true], 200),
        ]);

        User::query()->create([
            'account' => 'admin2',
            'password' => Hash::make('password123'),
            'name' => '另一位管理員',
            'role' => 'admin',
            'is_active' => true,
            'line_user_id' => 'Uotheradmin',
            'receives_office_reminders' => false,
        ]);

        DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => '2026-12-28',
            'needs_invoice' => true,
            'needs_mail' => true,
            'invoice_planned_date' => '2026-12-26',
            'invoice_title' => '測試公司',
            'invoice_tax_id' => '12345678',
            'customer_name' => '預開客戶',
            'pricing_lines' => [[
                'ac_units' => 1,
                'unit_price' => 1500,
                'invoice_type' => 'duplicate',
                'charge_customer_tax' => true,
            ]],
        ]));

        $this->artisan('app:send-office-reminders')
            ->assertSuccessful();

        Http::assertSent(function ($request) {
            $text = $request['messages'][0]['text'] ?? '';

            return $request->url() === 'https://api.line.me/v2/bot/message/push'
                && $request['to'] === 'Uadminline'
                && str_contains($text, '預開 2026-12-26')
                && str_contains($text, '預開客戶');
        });

        Http::assertNotSent(function ($request) {
            return ($request['to'] ?? null) === 'Uotheradmin';
        });

        Carbon::setTestNow();
    }

    public function test_unpaid_remittance_from_last_month_stays_until_confirmed(): void
    {
        Sanctum::actingAs($this->admin);

        $workDate = now()->subMonth()->startOfMonth()->toDateString();
        $schedule = DailySchedule::query()->create($this->scheduleAttributes([
            'user_id' => $this->employee->id,
            'work_date' => $workDate,
            'pricing_lines' => [
                ['ac_units' => 2, 'unit_price' => 1000],
            ],
            'ac_units' => 2,
            'cleaning_price' => 2000,
            'unit_price' => 1000,
        ]));

        $report = DailyReport::query()->create([
            'schedule_id' => $schedule->id,
            'planned_units' => 2,
            'completed_units' => 2,
            'collected_amount' => 0,
            'paid_to_company' => true,
        ]);
        CompanyRemittanceSupport::syncForReport($report);

        $thisMonth = now()->format('Y-m');
        $lastMonth = substr($workDate, 0, 7);

        $this->getJson('/api/admin/remittance-tracking?year_month='.$thisMonth)
            ->assertOk()
            ->assertJsonPath('data.pending.0.amount', 2000)
            ->assertJsonPath('data.pending.0.carried_forward', true);

        $remittanceId = $report->fresh()->companyRemittance->id;

        $this->patchJson("/api/admin/remittance-tracking/{$remittanceId}/confirm")
            ->assertOk();

        $this->getJson('/api/admin/remittance-tracking?year_month='.$thisMonth)
            ->assertOk()
            ->assertJsonPath('data.pending', [])
            ->assertJsonPath('data.totals.pending_amount', 0);

        $this->getJson('/api/admin/remittance-tracking?year_month='.$lastMonth)
            ->assertOk()
            ->assertJsonPath('data.confirmed.0.amount', 2000);
    }

    public function test_admin_can_toggle_office_reminder_flag(): void
    {
        Sanctum::actingAs($this->admin);

        $this->patchJson('/api/admin/users/'.$this->admin->id, [
            'receives_office_reminders' => false,
        ])->assertOk()
            ->assertJsonPath('data.receives_office_reminders', false);

        $this->assertFalse((bool) $this->admin->fresh()->receives_office_reminders);
        $this->assertCount(0, OfficeReminderPushSupport::recipients());
    }

    public function test_cron_office_reminder_requires_secret(): void
    {
        config(['services.cron.secret' => 'cron-secret']);

        $this->getJson('/api/cron/send-office-reminders')
            ->assertUnauthorized();

        $this->getJson('/api/cron/send-office-reminders?token=cron-secret&dry_run=1')
            ->assertOk()
            ->assertJsonPath('data.dry_run', true);
    }
}
