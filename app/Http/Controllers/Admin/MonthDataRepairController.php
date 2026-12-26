<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\MonthDataRepairSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonthDataRepairController extends Controller
{
    public function preview(Request $request): JsonResponse
    {
        $yearMonth = $this->yearMonth($request);

        try {
            return $this->success(
                MonthDataRepairSupport::run($yearMonth, dryRun: true),
                '本月資料預覽完成'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function run(Request $request): JsonResponse
    {
        $yearMonth = $this->yearMonth($request);

        try {
            return $this->success(
                MonthDataRepairSupport::run($yearMonth, dryRun: false),
                '本月資料已重跑完成'
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    private function yearMonth(Request $request): string
    {
        $validated = $request->validate([
            'year_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        return $validated['year_month'] ?? now()->format('Y-m');
    }
}
