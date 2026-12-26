<?php

namespace App\Support;

use App\Models\CleaningProject;
use App\Models\DailySchedule;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class MonthDataRepairSupport
{
    /**
     * @return array<string, mixed>
     */
    public static function run(string $yearMonth, bool $dryRun = true): array
    {
        [$start, $end, $year, $month] = self::monthBounds($yearMonth);
        $projects = self::projectsForMonth($start, $end);

        $beforeSnapshots = $projects->mapWithKeys(
            fn (CleaningProject $project) => [$project->id => self::inspectProject($project)]
        );

        $cleanup = ScheduleBackfillSupport::cleanupObsoleteProjectReports(
            yearMonth: $yearMonth,
            dryRun: $dryRun,
        );

        $projectResults = [];
        $repairedCount = 0;
        $errorCount = 0;

        foreach ($projects as $project) {
            $before = $beforeSnapshots[$project->id];
            $error = null;
            $needsManual = (bool) $before['needs_manual'];

            if (! $dryRun && ! $needsManual) {
                try {
                    self::repairProject($project);
                    $project = $project->fresh(['employees', 'schedules.dailyReport', 'schedules.user']) ?? $project;
                } catch (\Throwable $exception) {
                    $error = $exception->getMessage();
                    $errorCount++;
                }
            }

            $after = $dryRun || $needsManual
                ? ($needsManual ? $before : self::expectedAfter($before))
                : self::inspectProject($project);

            $changed = $before['issues'] !== [] && ! $needsManual;
            if (! $dryRun && $changed && $error === null) {
                $repairedCount++;
            }

            $projectResults[] = [
                'project_id' => (int) $project->id,
                'project_code' => $project->project_code,
                'title' => $project->title,
                'customer_name' => $project->customer_name,
                'assignments' => $before['assignments'],
                'before' => $before['totals'],
                'after' => $after['totals'],
                'issues' => $before['issues'],
                'remaining_issues' => $dryRun ? [] : $after['issues'],
                'needs_repair' => $changed,
                'needs_manual' => $needsManual,
                'repaired' => ! $dryRun && $changed && $error === null && $after['issues'] === [],
                'error' => $error,
            ];
        }

        $backfill = ScheduleBackfillSupport::backfillMissingReports(
            yearMonth: $yearMonth,
            dryRun: $dryRun,
        );

        $remittanceSynced = 0;

        if (! $dryRun) {
            CompanyRemittanceSupport::syncForMonth($year, $month);

            foreach ($projects as $project) {
                if (! $project->expects_company_remittance) {
                    continue;
                }

                CompanyRemittanceSupport::dedupeProjectRemittances($project->fresh() ?? $project);
                $remittanceSynced++;
            }
        } else {
            $remittanceSynced = $projects
                ->filter(fn (CleaningProject $project) => (bool) $project->expects_company_remittance)
                ->count();
        }

        $issueCount = collect($projectResults)->sum(fn (array $row) => count($row['issues']))
            + (int) $cleanup['ghost_reports']
            + (int) $cleanup['duplicate_schedules']
            + (int) $backfill['matched'];

        return [
            'year_month' => $yearMonth,
            'dry_run' => $dryRun,
            'project_count' => count($projectResults),
            'issue_count' => $issueCount,
            'needs_repair_count' => collect($projectResults)->where('needs_repair', true)->count(),
            'needs_manual_count' => collect($projectResults)->where('needs_manual', true)->count(),
            'repaired_count' => $repairedCount,
            'error_count' => $errorCount,
            'cleanup' => $cleanup,
            'backfill' => $backfill,
            'remittance_project_count' => $remittanceSynced,
            'projects' => $projectResults,
        ];
    }

    /**
     * @return array{0:Carbon,1:Carbon,2:int,3:int}
     */
    private static function monthBounds(string $yearMonth): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $yearMonth)) {
            throw new \InvalidArgumentException('月份格式須為 YYYY-MM');
        }

        $start = Carbon::createFromFormat('Y-m-d', $yearMonth.'-01')->startOfDay();

        if (! $start) {
            throw new \InvalidArgumentException('月份格式須為 YYYY-MM');
        }

        return [$start, $start->copy()->endOfMonth(), (int) $start->year, (int) $start->month];
    }

    /**
     * @return Collection<int, CleaningProject>
     */
    private static function projectsForMonth(Carbon $start, Carbon $end): Collection
    {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        return CleaningProject::query()
            ->with(['employees', 'schedules.dailyReport', 'schedules.user'])
            ->where(function ($query) use ($startDate, $endDate) {
                $query->where(function ($dates) use ($startDate, $endDate) {
                    $dates->whereDate('planned_start_date', '<=', $endDate)
                        ->whereDate('planned_end_date', '>=', $startDate);
                })->orWhereHas('schedules', function ($schedules) use ($startDate, $endDate) {
                    $schedules->whereBetween('work_date', [$startDate, $endDate]);
                });
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{
     *     assignments:list<array{user_id:int,name:string,assigned_units:int,report_units:int}>,
     *     totals:array{total_ac_units:int,assigned_units:int,settlement_units:int,completed_units:int,supplement_units:int},
     *     issues:list<string>,
     *     needs_manual:bool
     * }
     */
    private static function inspectProject(CleaningProject $project): array
    {
        $project->loadMissing(['employees', 'schedules.dailyReport']);
        $assignments = self::resolveAssignments($project);
        $assignedTotal = (int) array_sum(array_column($assignments, 'assigned_units'));

        $settlementSchedules = $project->schedules->filter(
            fn (DailySchedule $schedule) => in_array($schedule->schedule_kind, [
                CleaningProject::SCHEDULE_KIND_ASSIGNMENT,
                CleaningProject::SCHEDULE_KIND_REGULAR,
            ], true)
        );
        $supplementSchedules = $project->schedules->where(
            'schedule_kind',
            CleaningProject::SCHEDULE_KIND_SUPPLEMENT,
        );

        $settlementUnits = (int) $settlementSchedules->sum('ac_units');
        $supplementUnits = (int) $supplementSchedules->sum('ac_units');
        $completedUnits = (int) $settlementSchedules->sum(
            fn (DailySchedule $schedule) => (int) ($schedule->dailyReport?->completed_units ?? 0)
        ) + (int) $supplementSchedules->sum(
            fn (DailySchedule $schedule) => (int) ($schedule->dailyReport?->completed_units ?? 0)
        );
        $expectedTotal = $assignedTotal + $supplementUnits;
        $issues = [];
        $splitMismatch = false;
        $settlementReportTotal = 0;
        $reportLabels = [];

        foreach ($project->employees as $employee) {
            $employeeSettlements = $settlementSchedules->where('user_id', $employee->id);
            $duplicateCount = max(0, $employeeSettlements->count() - 1);

            if ($duplicateCount > 0) {
                $issues[] = sprintf('%s 有 %d 筆重複結算班表', $employee->name, $duplicateCount);
            }

            $assignedUnits = (int) (collect($assignments)->firstWhere('user_id', (int) $employee->id)['assigned_units'] ?? 0);
            $reportUnits = (int) $employeeSettlements->sum(
                fn (DailySchedule $schedule) => (int) ($schedule->dailyReport?->completed_units ?? 0)
            );
            $settlementReportTotal += $reportUnits;
            $reportLabels[] = $employee->name.' '.$reportUnits.' 台';

            foreach ($assignments as $index => $assignment) {
                if ((int) $assignment['user_id'] === (int) $employee->id) {
                    $assignments[$index]['report_units'] = $reportUnits;
                }
            }

            if ($employeeSettlements->isNotEmpty() && $reportUnits !== $assignedUnits) {
                $splitMismatch = true;
            }
        }

        $needsManual = $assignedTotal > 0
            && $splitMismatch
            && $settlementReportTotal === $assignedTotal;

        if ($needsManual) {
            $issues[] = '回報分台與原分台不同，合計仍是 '.$assignedTotal.' 台。這筆請手動修改：'.implode('、', $reportLabels);
        } else {
            foreach ($project->employees as $employee) {
                $employeeSettlements = $settlementSchedules->where('user_id', $employee->id);
                $assignedUnits = (int) (collect($assignments)->firstWhere('user_id', (int) $employee->id)['assigned_units'] ?? 0);
                $reportUnits = (int) $employeeSettlements->sum(
                    fn (DailySchedule $schedule) => (int) ($schedule->dailyReport?->completed_units ?? 0)
                );

                if ($assignedUnits > 0 && $employeeSettlements->isNotEmpty() && $reportUnits !== $assignedUnits) {
                    $issues[] = sprintf('%s 回報 %d 台，分台應為 %d 台', $employee->name, $reportUnits, $assignedUnits);
                }
            }

            if ($assignedTotal > 0 && $settlementUnits !== $assignedTotal) {
                $issues[] = sprintf('結算班表合計 %d 台，分台合計 %d 台', $settlementUnits, $assignedTotal);
            }

            if ($assignedTotal > 0 && (int) $project->total_ac_units !== $expectedTotal) {
                $issues[] = sprintf('專案總台數 %d 台，應為 %d 台', (int) $project->total_ac_units, $expectedTotal);
            }
        }

        if ($needsManual && (int) $project->total_ac_units !== $settlementReportTotal + $supplementUnits) {
            $issues[] = sprintf('專案總台數目前 %d 台，手動修改後會依你填的台數重算', (int) $project->total_ac_units);
        }

        return [
            'assignments' => $assignments,
            'totals' => [
                'total_ac_units' => (int) $project->total_ac_units,
                'assigned_units' => $assignedTotal,
                'settlement_units' => $settlementUnits,
                'completed_units' => $completedUnits,
                'supplement_units' => $supplementUnits,
            ],
            'issues' => array_values(array_unique($issues)),
            'needs_manual' => $needsManual,
        ];
    }

    /**
     * @param  array{
     *     assignments:list<array{user_id:int,name:string,assigned_units:int,report_units?:int}>,
     *     totals:array{total_ac_units:int,assigned_units:int,settlement_units:int,completed_units:int,supplement_units:int},
     *     issues:list<string>,
     *     needs_manual?:bool
     * }  $before
     * @return array{
     *     assignments:list<array{user_id:int,name:string,assigned_units:int,report_units?:int}>,
     *     totals:array{total_ac_units:int,assigned_units:int,settlement_units:int,completed_units:int,supplement_units:int},
     *     issues:list<string>,
     *     needs_manual?:bool
     * }
     */
    private static function expectedAfter(array $before): array
    {
        $assignedTotal = (int) $before['totals']['assigned_units'];
        $supplementUnits = (int) $before['totals']['supplement_units'];

        if ($assignedTotal < 1 || ! empty($before['needs_manual'])) {
            return $before;
        }

        return [
            'assignments' => $before['assignments'],
            'totals' => [
                'total_ac_units' => $assignedTotal + $supplementUnits,
                'assigned_units' => $assignedTotal,
                'settlement_units' => $assignedTotal,
                'completed_units' => $assignedTotal + $supplementUnits,
                'supplement_units' => $supplementUnits,
            ],
            'issues' => [],
            'needs_manual' => false,
        ];
    }

    /**
     * @return list<array{user_id:int,name:string,assigned_units:int,report_units:int}>
     */
    private static function resolveAssignments(CleaningProject $project): array
    {
        $assignments = [];
        $pivotTotal = 0;

        foreach ($project->employees as $employee) {
            $units = (int) ($employee->pivot?->assigned_units ?? 0);
            $assignments[] = [
                'user_id' => (int) $employee->id,
                'name' => (string) $employee->name,
                'assigned_units' => $units,
                'report_units' => 0,
            ];
            $pivotTotal += $units;
        }

        if ($pivotTotal >= 1) {
            return $assignments;
        }

        return collect($assignments)->map(function (array $assignment) use ($project) {
            $schedule = $project->schedules
                ->filter(fn (DailySchedule $row) => (int) $row->user_id === $assignment['user_id']
                    && in_array($row->schedule_kind, [
                        CleaningProject::SCHEDULE_KIND_ASSIGNMENT,
                        CleaningProject::SCHEDULE_KIND_REGULAR,
                    ], true))
                ->sort(function (DailySchedule $left, DailySchedule $right) {
                    $leftRank = $left->schedule_kind === CleaningProject::SCHEDULE_KIND_ASSIGNMENT ? 0 : 1;
                    $rightRank = $right->schedule_kind === CleaningProject::SCHEDULE_KIND_ASSIGNMENT ? 0 : 1;

                    return $leftRank <=> $rightRank ?: $left->id <=> $right->id;
                })
                ->first();

            $assignment['assigned_units'] = (int) ($schedule?->ac_units ?? 0);

            return $assignment;
        })->values()->all();
    }

    private static function repairProject(CleaningProject $project): void
    {
        $project->loadMissing(['employees', 'schedules.dailyReport']);

        if ($project->employees->isEmpty()) {
            CleaningProjectSupport::recalculateProjectTotals($project);

            return;
        }

        $assignments = self::resolveAssignments($project);
        $assignedTotal = (int) array_sum(array_column($assignments, 'assigned_units'));

        if ($assignedTotal < 1) {
            CleaningProjectSupport::recalculateProjectTotals($project);

            if ($project->expects_company_remittance) {
                CompanyRemittanceSupport::syncForProject($project->fresh() ?? $project);
            }

            return;
        }

        CleaningProjectSupport::updateEmployeeAssignments(
            $project,
            collect($assignments)->map(fn (array $assignment) => [
                'user_id' => $assignment['user_id'],
                'assigned_units' => $assignment['assigned_units'],
            ])->all(),
        );
    }
}
