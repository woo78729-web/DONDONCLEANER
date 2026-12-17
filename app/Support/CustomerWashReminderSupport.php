<?php

namespace App\Support;

use App\Models\CleaningProject;
use App\Models\CustomerWashReminder;
use App\Models\DailySchedule;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class CustomerWashReminderSupport
{
    public const MIN_UNITS = 5;

    /**
     * @return array{min_units: int, due_count: int, items: list<array<string, mixed>>}
     */
    public static function payload(): array
    {
        $items = self::items();

        return [
            'min_units' => self::MIN_UNITS,
            'due_count' => count(array_filter($items, fn (array $item) => $item['due'])),
            'items' => $items,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function items(): array
    {
        $projects = CleaningProject::query()
            ->select([
                'id',
                'customer_name',
                'customer_phone',
                'customer_address',
                'service_area',
                'customer_source',
                'total_ac_units',
                'invoice_tax_id',
                'invoice_title',
            ])
            ->get()
            ->keyBy('id');

        $schedules = DailySchedule::query()
            ->where('schedule_kind', '!=', CleaningProject::SCHEDULE_KIND_CALENDAR_BLOCK)
            ->select([
                'id',
                'work_date',
                'customer_name',
                'customer_phone',
                'customer_address',
                'service_area',
                'customer_source',
                'ac_units',
                'invoice_tax_id',
                'invoice_title',
                'cleaning_project_id',
            ])
            ->orderBy('work_date')
            ->orderBy('id')
            ->get();

        $groups = self::groupSchedules($schedules, $projects);
        $contacts = CustomerWashReminder::query()->get()->keyBy('customer_key');
        $today = Carbon::now(config('app.timezone'))->startOfDay();
        $items = [];

        foreach ($groups as $key => $group) {
            if (! $group['large'] && ! $group['has_tax']) {
                continue;
            }

            $last = Carbon::parse($group['last_work_date'], config('app.timezone'))->startOfDay();
            $contact = $contacts->get($key);
            $contactedOn = $contact?->contacted_on
                ? Carbon::parse($contact->contacted_on, config('app.timezone'))->startOfDay()
                : null;
            $anchor = $contactedOn && $contactedOn->greaterThan($last) ? $contactedOn : $last;
            $dueOn = $anchor->copy()->addYear();
            $reasons = [];

            if ($group['large']) {
                $reasons[] = self::MIN_UNITS.'台以上';
            }
            if ($group['has_tax']) {
                $reasons[] = '有統編';
            }

            $items[] = [
                'customer_key' => $key,
                'customer_name' => $group['customer_name'],
                'customer_phone' => $group['customer_phone'],
                'customer_address' => $group['customer_address'],
                'service_area' => $group['service_area'],
                'customer_source' => $group['customer_source'] !== '' ? $group['customer_source'] : 'phone',
                'invoice_tax_id' => $group['invoice_tax_id'],
                'invoice_title' => $group['invoice_title'],
                'peak_units' => $group['peak_units'],
                'last_units' => $group['last_units'],
                'last_work_date' => $last->toDateString(),
                'contacted_on' => $contactedOn?->toDateString(),
                'due_on' => $dueOn->toDateString(),
                'due' => $dueOn->lessThanOrEqualTo($today),
                'reasons' => $reasons,
            ];
        }

        usort($items, function (array $left, array $right): int {
            if ($left['due'] !== $right['due']) {
                return $left['due'] ? -1 : 1;
            }

            $field = $left['due'] ? 'last_work_date' : 'due_on';

            return strcmp((string) $left[$field], (string) $right[$field]);
        });

        return $items;
    }

    public static function markContacted(string $customerKey, ?int $userId): void
    {
        CustomerWashReminder::query()->updateOrCreate(
            ['customer_key' => $customerKey],
            [
                'contacted_on' => Carbon::now(config('app.timezone'))->toDateString(),
                'contacted_by' => $userId,
            ],
        );
    }

    public static function clearContacted(string $customerKey): void
    {
        CustomerWashReminder::query()->where('customer_key', $customerKey)->delete();
    }

    /**
     * @param  Collection<int, DailySchedule>  $schedules
     * @param  Collection<int|string, CleaningProject>  $projects
     * @return array<string, array<string, mixed>>
     */
    private static function groupSchedules(Collection $schedules, Collection $projects): array
    {
        $groups = [];

        foreach ($schedules as $schedule) {
            $project = $schedule->cleaning_project_id
                ? $projects->get($schedule->cleaning_project_id)
                : null;
            $phone = self::digits($schedule->customer_phone) ?: self::digits($project?->customer_phone);
            $tax = self::digits($schedule->invoice_tax_id) ?: self::digits($project?->invoice_tax_id);
            $key = $phone !== '' ? 'phone:'.$phone : ($tax !== '' ? 'tax:'.$tax : '');

            if ($key === '') {
                continue;
            }

            $units = max((int) $schedule->ac_units, (int) ($project->total_ac_units ?? 0));
            $workDate = $schedule->work_date instanceof Carbon
                ? $schedule->work_date->toDateString()
                : Carbon::parse((string) $schedule->work_date, config('app.timezone'))->toDateString();
            $group = $groups[$key] ?? [
                'customer_name' => '',
                'customer_phone' => '',
                'customer_address' => '',
                'service_area' => '',
                'customer_source' => '',
                'invoice_tax_id' => '',
                'invoice_title' => '',
                'peak_units' => 0,
                'last_units' => 0,
                'last_work_date' => '',
                'large' => false,
                'has_tax' => false,
            ];

            $group['peak_units'] = max($group['peak_units'], $units);
            $group['large'] = $group['large'] || $units >= self::MIN_UNITS;
            $group['has_tax'] = $group['has_tax'] || $tax !== '';

            if ($tax !== '' && $group['invoice_tax_id'] === '') {
                $group['invoice_tax_id'] = $tax;
            }
            if ($group['invoice_title'] === '') {
                $group['invoice_title'] = trim((string) ($schedule->invoice_title ?: ($project->invoice_title ?? '')));
            }

            if ($group['last_work_date'] === '' || $workDate >= $group['last_work_date']) {
                $group['last_work_date'] = $workDate;
                $name = trim((string) ($schedule->customer_name ?: ($project->customer_name ?? '')));
                $phoneText = trim((string) ($schedule->customer_phone ?: ($project->customer_phone ?? '')));
                $address = trim((string) ($schedule->customer_address ?: ($project->customer_address ?? '')));
                $title = trim((string) ($schedule->invoice_title ?: ($project->invoice_title ?? '')));
                $source = trim((string) ($schedule->customer_source ?: ($project->customer_source ?? '')));
                $area = trim((string) ($schedule->service_area ?: ($project->service_area ?? '')));
                $group['last_units'] = $units;

                if ($name !== '') {
                    $group['customer_name'] = $name;
                }
                if ($phoneText !== '') {
                    $group['customer_phone'] = $phoneText;
                }
                if ($address !== '') {
                    $group['customer_address'] = $address;
                }
                if ($title !== '') {
                    $group['invoice_title'] = $title;
                }
                if ($tax !== '') {
                    $group['invoice_tax_id'] = $tax;
                }
                if ($source !== '') {
                    $group['customer_source'] = $source;
                }
                if ($area !== '') {
                    $group['service_area'] = $area;
                }
            }

            $groups[$key] = $group;
        }

        return $groups;
    }

    private static function digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }
}
