<?php

namespace App\Support;

use App\Models\CleaningProject;
use App\Models\CompanyRemittance;
use App\Models\DailyReport;
use App\Models\DailySchedule;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class OfficeReminderPushSupport
{
    public const OFFICE_ROLES = ['admin', 'finance', 'customer_service'];

    /**
     * @return array{
     *   date: string,
     *   invoice_count: int,
     *   remittance_count: int,
     *   recipients: int,
     *   sent: int,
     *   failed: int,
     *   skipped: int,
     *   message: string,
     *   details: list<array<string, mixed>>
     * }
     */
    public static function send(?Carbon $day = null, bool $dryRun = false): array
    {
        $day = ($day ?? now())->copy()->startOfDay();
        $invoices = self::invoiceItems($day);
        $remittances = self::remittanceItems($day);
        $message = self::buildMessage($day->toDateString(), $invoices, $remittances);
        $recipients = self::recipients();

        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $details = [];

        if ($invoices->isEmpty() && $remittances->isEmpty()) {
            return [
                'date' => $day->toDateString(),
                'invoice_count' => 0,
                'remittance_count' => 0,
                'recipients' => $recipients->count(),
                'sent' => 0,
                'failed' => 0,
                'skipped' => $recipients->count(),
                'message' => $message,
                'details' => $recipients->map(fn (User $user) => [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'status' => 'skipped_empty',
                ])->values()->all(),
            ];
        }

        foreach ($recipients as $user) {
            if ($dryRun) {
                $sent++;
                $details[] = [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'status' => 'dry_run',
                ];
                continue;
            }

            $ok = LinePushSupport::pushText((string) $user->line_user_id, $message);

            if ($ok) {
                $sent++;
                $details[] = [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'status' => 'sent',
                ];
            } else {
                $failed++;
                $details[] = [
                    'user_id' => $user->id,
                    'name' => $user->name,
                    'status' => 'failed',
                ];
            }
        }

        if ($recipients->isEmpty()) {
            $skipped = 1;
        }

        return [
            'date' => $day->toDateString(),
            'invoice_count' => $invoices->count(),
            'remittance_count' => $remittances->count(),
            'recipients' => $recipients->count(),
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
            'message' => $message,
            'details' => $details,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function invoiceItems(?Carbon $day = null): Collection
    {
        $day = ($day ?? now())->copy()->startOfDay();
        $tomorrow = $day->copy()->addDay()->toDateString();
        $today = $day->toDateString();
        $seen = [];
        $items = collect();

        DailySchedule::query()
            ->with(['dailyReport', 'cleaningProject'])
            ->where('needs_invoice', true)
            ->where('invoice_sent', false)
            ->where('schedule_kind', '!=', CleaningProject::SCHEDULE_KIND_CALENDAR_BLOCK)
            ->orderByRaw('invoice_planned_date is null')
            ->orderBy('invoice_planned_date')
            ->orderBy('work_date')
            ->orderBy('id')
            ->get()
            ->each(function (DailySchedule $schedule) use ($today, $tomorrow, &$seen, $items) {
                if ($schedule->dailyReport?->invoice_sent) {
                    return;
                }

                $item = self::invoiceItemFromSchedule($schedule, $today, $tomorrow);

                if ($item === null) {
                    return;
                }

                $key = $item['dedupe_key'];

                if (isset($seen[$key])) {
                    return;
                }

                $seen[$key] = true;
                $items->push($item);
            });

        DailyReport::query()
            ->with(['dailySchedule.cleaningProject'])
            ->where('needs_invoice_and_mail', true)
            ->where('invoice_sent', false)
            ->orderBy('id')
            ->get()
            ->each(function (DailyReport $report) use ($today, $tomorrow, &$seen, $items) {
                $schedule = $report->dailySchedule;

                if (! $schedule || $schedule->invoice_sent) {
                    return;
                }

                $item = self::invoiceItemFromSchedule($schedule, $today, $tomorrow);

                if ($item === null) {
                    return;
                }

                $key = $item['dedupe_key'];

                if (isset($seen[$key])) {
                    return;
                }

                $seen[$key] = true;
                $items->push($item);
            });

        return $items->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function remittanceItems(?Carbon $day = null): Collection
    {
        $day = ($day ?? now())->copy()->startOfDay();
        $today = $day->toDateString();

        CompanyRemittanceSupport::prepareAlertRemittances();

        return CompanyRemittance::query()
            ->with([
                'report.dailySchedule.user:id,name,account',
                'report.dailySchedule.cleaningProject',
                'cleaningProject.schedules.user:id,name',
            ])
            ->whereIn('status', [CompanyRemittance::STATUS_PENDING, CompanyRemittance::STATUS_REMINDED])
            ->orderBy('expected_remittance_date')
            ->orderBy('id')
            ->get()
            ->filter(function (CompanyRemittance $remittance) use ($today) {
                $payload = CompanyRemittanceSupport::payload($remittance);
                $anchor = $payload['expected_remittance_date'] ?: $payload['work_date'];

                return is_string($anchor) && $anchor !== '' && $anchor <= $today;
            })
            ->unique(fn (CompanyRemittance $remittance) => CompanyRemittanceSupport::alertDedupeKey($remittance))
            ->map(function (CompanyRemittance $remittance) use ($day) {
                $payload = CompanyRemittanceSupport::payload($remittance);
                $anchor = $payload['expected_remittance_date'] ?: $payload['work_date'];
                $overdueDays = 0;

                if (is_string($anchor) && $anchor !== '') {
                    $overdueDays = Carbon::parse($anchor)->startOfDay()->diffInDays($day, false);
                }

                return [
                    'id' => $payload['id'],
                    'customer_name' => $payload['customer_name'] ?: '-',
                    'customer_address' => $payload['customer_address'] ?: '-',
                    'amount' => (int) $payload['amount'],
                    'expected_remittance_date' => $payload['expected_remittance_date'],
                    'work_date' => $payload['work_date'],
                    'status_label' => $payload['status_label'],
                    'project_code' => $payload['project_code'],
                    'overdue_days' => max(0, (int) $overdueDays),
                    'is_overdue' => (bool) $payload['is_overdue'] || $overdueDays >= CompanyRemittanceSupport::OVERDUE_DAYS,
                ];
            })
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $invoices
     * @param  Collection<int, array<string, mixed>>  $remittances
     */
    public static function buildMessage(string $date, Collection $invoices, Collection $remittances): string
    {
        $lines = [
            "發票／匯款提醒 ({$date})",
        ];

        $early = $invoices->where('kind', 'early')->values();
        $due = $invoices->where('kind', '!=', 'early')->values();

        $lines[] = '';
        $lines[] = '【開發票】共 '.$invoices->count().' 筆';

        if ($invoices->isEmpty()) {
            $lines[] = '目前沒有要開的發票。';
        } else {
            if ($early->isNotEmpty()) {
                $lines[] = '預開／提早開：';
                foreach ($early as $item) {
                    $lines[] = self::invoiceLine($item);
                }
            }

            if ($due->isNotEmpty()) {
                $lines[] = '待開發票：';
                foreach ($due as $item) {
                    $lines[] = self::invoiceLine($item);
                }
            }
        }

        $lines[] = '';
        $lines[] = '【未入帳匯款】共 '.$remittances->count().' 筆';

        if ($remittances->isEmpty()) {
            $lines[] = '目前沒有未入帳匯款。';
        } else {
            foreach ($remittances as $item) {
                $lines[] = self::remittanceLine($item);
            }
        }

        $lines[] = '';
        $lines[] = '開完發票或確認入帳後，系統就不會再列出該筆。';

        return implode("\n", $lines);
    }

    /**
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->where('receives_office_reminders', true)
            ->whereNotNull('line_user_id')
            ->where('line_user_id', '!=', '')
            ->orderBy('id')
            ->get(['id', 'name', 'role', 'line_user_id'])
            ->unique('line_user_id')
            ->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function invoiceItemFromSchedule(DailySchedule $schedule, string $today, string $tomorrow): ?array
    {
        $planned = $schedule->invoice_planned_date?->format('Y-m-d');
        $workDate = $schedule->work_date?->format('Y-m-d') ?? (string) $schedule->work_date;
        $isEarly = is_string($planned) && $planned !== '';

        if ($isEarly) {
            if ($planned > $tomorrow) {
                return null;
            }
        } elseif ($workDate === '' || $workDate > $today) {
            return null;
        }

        $project = $schedule->cleaningProject;
        $amount = (int) ($schedule->cleaning_price ?? 0);

        if ($project && (int) $project->cleaning_price > 0) {
            $amount = (int) $project->cleaning_price;
        }

        return [
            'dedupe_key' => $project?->id ? 'project:'.$project->id : 'schedule:'.$schedule->id,
            'kind' => $isEarly ? 'early' : 'due',
            'schedule_id' => $schedule->id,
            'project_code' => $project?->project_code,
            'customer_name' => $schedule->customer_name ?: ($project?->customer_name ?: '-'),
            'customer_address' => $schedule->customer_address ?: ($project?->customer_address ?: '-'),
            'invoice_title' => $schedule->invoice_title ?: ($project?->invoice_title ?? null),
            'invoice_tax_id' => $schedule->invoice_tax_id ?: ($project?->invoice_tax_id ?? null),
            'planned_date' => $planned,
            'work_date' => $workDate,
            'amount' => $amount,
            'is_due_today' => ($isEarly ? $planned : $workDate) === $today,
            'is_overdue' => ($isEarly ? $planned : $workDate) < $today,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function invoiceLine(array $item): string
    {
        $when = $item['kind'] === 'early'
            ? '預開 '.($item['planned_date'] ?: '-')
            : '施工 '.($item['work_date'] ?: '-');

        if (! empty($item['is_overdue'])) {
            $when .= '（已到期待開）';
        } elseif (! empty($item['is_due_today'])) {
            $when .= '（今天）';
        }

        $title = trim((string) ($item['invoice_title'] ?? ''));
        $taxId = trim((string) ($item['invoice_tax_id'] ?? ''));
        $invoiceBits = array_filter([$title !== '' ? $title : null, $taxId !== '' ? '統編 '.$taxId : null]);

        return sprintf(
            '· %s｜%s｜%s｜%s 元%s',
            $when,
            $item['customer_name'] ?: '-',
            $item['customer_address'] ?: '-',
            number_format((int) $item['amount']),
            $invoiceBits !== [] ? '｜'.implode(' ', $invoiceBits) : '',
        );
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function remittanceLine(array $item): string
    {
        $date = $item['expected_remittance_date'] ?: $item['work_date'] ?: '-';
        $suffix = '';

        if (! empty($item['is_overdue'])) {
            $suffix = '（逾時 '.$item['overdue_days'].' 天）';
        } elseif (($item['overdue_days'] ?? 0) > 0) {
            $suffix = '（已過 '.$item['overdue_days'].' 天）';
        }

        $project = ! empty($item['project_code']) ? '｜專案 '.$item['project_code'] : '';

        return sprintf(
            '· %s｜%s｜%s｜%s 元｜%s%s%s',
            $date,
            $item['customer_name'] ?: '-',
            $item['customer_address'] ?: '-',
            number_format((int) $item['amount']),
            $item['status_label'] ?: '待匯款',
            $suffix,
            $project,
        );
    }
}
