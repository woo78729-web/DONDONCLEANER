<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\CustomerWashReminderSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerWashReminderController extends Controller
{
    public function index(): JsonResponse
    {
        return $this->success(CustomerWashReminderSupport::payload(), '回訪提醒查詢成功');
    }

    public function contact(Request $request): JsonResponse
    {
        $customerKey = $this->customerKey($request);

        if (! $this->knownCustomer($customerKey)) {
            return $this->error('找不到這位客戶', 422);
        }

        CustomerWashReminderSupport::markContacted($customerKey, $request->user()?->id);

        return $this->success(CustomerWashReminderSupport::payload(), '已記下聯絡，一年後再提醒');
    }

    public function clear(Request $request): JsonResponse
    {
        CustomerWashReminderSupport::clearContacted($this->customerKey($request));

        return $this->success(CustomerWashReminderSupport::payload(), '已恢復提醒');
    }

    private function customerKey(Request $request): string
    {
        return $request->validate([
            'customer_key' => ['required', 'string', 'max:80'],
        ])['customer_key'];
    }

    private function knownCustomer(string $customerKey): bool
    {
        foreach (CustomerWashReminderSupport::items() as $item) {
            if ($item['customer_key'] === $customerKey) {
                return true;
            }
        }

        return false;
    }
}
