<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\OfficeReminderPushSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfficeReminderController extends Controller
{
    public function preview(): JsonResponse
    {
        $day = now()->startOfDay();
        $invoices = OfficeReminderPushSupport::invoiceItems($day);
        $remittances = OfficeReminderPushSupport::remittanceItems($day);

        return $this->success([
            'date' => $day->toDateString(),
            'invoice_count' => $invoices->count(),
            'remittance_count' => $remittances->count(),
            'invoices' => $invoices,
            'remittances' => $remittances,
            'message' => OfficeReminderPushSupport::buildMessage(
                $day->toDateString(),
                $invoices,
                $remittances,
            ),
            'recipients' => OfficeReminderPushSupport::recipients()->map(fn ($user) => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role,
            ])->values(),
        ], '發票／匯款提醒預覽成功');
    }

    public function send(Request $request): JsonResponse
    {
        $result = OfficeReminderPushSupport::send(
            dryRun: $request->boolean('dry_run'),
        );

        if ($result['invoice_count'] === 0 && $result['remittance_count'] === 0) {
            return $this->success($result, '目前沒有要提醒的發票或匯款');
        }

        if ($result['recipients'] === 0) {
            return $this->error('尚未有帳號勾選「匯款及寄信提醒」並綁定 LINE，請先到系統人員設定', 422, $result);
        }

        if ($result['failed'] > 0 && $result['sent'] === 0) {
            return $this->error('LINE 提醒發送失敗，請確認 LINE 設定', 422, $result);
        }

        return $this->success(
            $result,
            $result['failed'] > 0
                ? 'LINE 提醒已送出，但有部分失敗'
                : '已用 LINE 送出發票／匯款提醒'
        );
    }
}
