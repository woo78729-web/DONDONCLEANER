<?php

namespace App\Console\Commands;

use App\Support\OfficeReminderPushSupport;
use Illuminate\Console\Command;

class SendOfficeReminders extends Command
{
    protected $signature = 'app:send-office-reminders
                            {--dry-run : 只預覽，不實際推播}';

    protected $description = '推播待開發票與未入帳匯款給已勾選提醒並綁定 LINE 的帳號';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = OfficeReminderPushSupport::send(dryRun: $dryRun);

        $this->info(sprintf(
            '%s發票／匯款提醒（%s）：發票 %d 筆，匯款 %d 筆，綁定內勤 %d 人，已發送 %d，失敗 %d，略過 %d',
            $dryRun ? '[預覽] ' : '',
            $result['date'],
            $result['invoice_count'],
            $result['remittance_count'],
            $result['recipients'],
            $result['sent'],
            $result['failed'],
            $result['skipped'],
        ));

        foreach ($result['details'] as $detail) {
            $this->line(sprintf(
                '  · %s (#%s) %s',
                $detail['name'] ?? '-',
                $detail['user_id'] ?? '-',
                $detail['status'] ?? '-',
            ));
        }

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
