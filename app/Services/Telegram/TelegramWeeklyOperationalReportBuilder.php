<?php

namespace App\Services\Telegram;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class TelegramWeeklyOperationalReportBuilder
{
    public function __construct(private readonly TelegramScheduledControlSummaryBuilder $source) {}

    public function build(string $date): array
    {
        $selected = $this->source->day($date);
        $start = $selected->startOfWeek(CarbonInterface::MONDAY);
        $end = $start->addDays(6);
        $current = $this->source->build($start->toDateString(), throughDate: $end->toDateString());
        $currentIssues = $this->issues($current['deliveries'] ?? [], $end);
        $hasData = ($current['deliveries'] ?? []) !== [] || ($current['missing_deliveries'] ?? []) !== [];
        $weekStart = CarbonImmutable::now('Europe/Rome')->startOfWeek(CarbonInterface::MONDAY);
        $comparison = null;

        if ($start->lt($weekStart)) {
            $previousStart = $start->subWeek();
            $previousEnd = $start->subDay();
            $previous = $this->source->build($previousStart->toDateString(), throughDate: $previousEnd->toDateString());
            $previousHasData = ($previous['deliveries'] ?? []) !== [] || ($previous['missing_deliveries'] ?? []) !== [];
            if ($hasData && $previousHasData) {
                $previousIssues = $this->issues($previous['deliveries'] ?? [], $previousEnd);
                $comparison = [
                    'period' => ['start' => $previousStart->toDateString(), 'end' => $previousEnd->toDateString()],
                    'delta' => $this->metrics($current, $currentIssues),
                    'previous' => $this->metrics($previous, $previousIssues),
                ];
            } else {
                $comparison = ['unavailable' => ! $hasData
                    ? 'Нет данных за выбранную неделю.'
                    : 'Нет данных за предыдущую полную неделю.'];
            }
        } else {
            $comparison = ['unavailable' => 'Сравнение доступно после завершения недели.'];
        }

        return [
            'period' => ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'timezone' => 'Europe/Rome'],
            'has_data' => $hasData,
            'totals' => $hasData ? $this->metrics($current, $currentIssues) : null,
            'districts' => $this->districts($current, $currentIssues, $hasData),
            'issues' => $currentIssues,
            'comparison' => $comparison,
        ];
    }

    private function metrics(array $summary, array $issues): array
    {
        $sent = collect($summary['deliveries'] ?? [])->where('eligible_for_statistics', true);
        $metrics = [
            'sent_controls' => $sent->count(),
            'completed_controls' => $sent->where('response_count', '>', 0)->count(),
            'problems_found' => count($issues),
            'problems_resolved' => collect($issues)->filter(fn (array $issue): bool => filled($issue['resolved_at'] ?? null))->count(),
            'problems_open' => collect($issues)->whereNull('resolved_at')->count(),
            'no_response_checkpoints' => (int) ($summary['totals']['districts_without_answer'] ?? collect($summary['deliveries'] ?? [])
                ->flatMap(fn (array $delivery) => $delivery['district_history'] ?? [])
                ->where('status', 'no_response')->count()),
        ];

        return $metrics;
    }

    private function districts(array $summary, array $issues, bool $hasData): array
    {
        $byName = collect($issues)->groupBy('district_key');
        $histories = collect($summary['deliveries'] ?? [])->flatMap(fn (array $delivery) => $delivery['district_history'] ?? []);

        return collect(ScheduledControlTypes::DISTRICTS)->map(function (string $name, string $key) use ($byName, $histories, $hasData): array {
            $districtIssues = $byName->get($key, collect());
            $stages = $districtIssues->flatMap(fn (array $issue) => $issue['stages'])->countBy()->sortDesc()->all();
            $delays = $districtIssues->sortByDesc('elapsed_minutes')->take(3)->map(fn (array $issue): array => [
                'elapsed_minutes' => $issue['elapsed_minutes'], 'status' => $issue['resolved_at'] ? 'resolved' : 'open',
                'discovered_at' => $issue['discovered_at'], 'reason' => $issue['reason'],
            ])->values()->all();

            return [
                'key' => $key, 'name' => $name, 'has_data' => $hasData,
                'problems' => $hasData ? $districtIssues->count() : null,
                'repeats' => $hasData ? $districtIssues->filter(fn (array $issue): bool => $issue['repeat_count'] > 0)->count() : null,
                'problematic_stages' => $hasData ? $stages : null,
                'unresolved' => $hasData ? $districtIssues->whereNull('resolved_at')->values()->all() : null,
                'longest_delays' => $hasData ? $delays : null,
                'unanswered_checkpoints' => $hasData ? $histories->where('district_key', $key)->where('status', 'no_response')->count() : null,
            ];
        })->values()->all();
    }

    private function issues(array $deliveries, CarbonImmutable $weekEnd): array
    {
        $byId = collect($deliveries)->keyBy('delivery_id');
        $issues = [];

        foreach ($deliveries as $delivery) {
            foreach ($delivery['district_history'] ?? [] as $history) {
                $events = collect($history['timeline'] ?? [])->sortBy('responded_at')->values();
                $firstProblem = $events->first(fn (array $event): bool => in_array($event['status'] ?? '', ['problem', 'partial'], true));
                if ($firstProblem === null) {
                    continue;
                }

                $rootId = $this->rootDeliveryId($delivery, $byId);
                $stage = $this->stageFamily((string) ($delivery['control_type'] ?? 'unknown'));
                $apartment = (string) ($firstProblem['apartment'] ?? '');
                $key = implode('|', [$rootId, $history['district_key'] ?? $history['district'], $apartment, $stage]);
                if (! isset($issues[$key])) {
                    $issues[$key] = [
                        'identity' => $key,
                        'district' => $history['district'],
                        'district_key' => $history['district_key'] ?? strtolower((string) $history['district']),
                        'apartment' => $apartment ?: null,
                        'reason' => null,
                        'discovered_at' => null,
                        'resolved_at' => null,
                        'source_url' => null,
                        'timeline' => [], 'stages' => [], 'repeat_count' => 0,
                        'elapsed_minutes' => 0,
                        '_root_id' => $rootId, '_stage' => $stage,
                    ];
                }
            }
        }

        foreach ($deliveries as $delivery) {
            foreach ($delivery['district_history'] ?? [] as $history) {
                $rootId = $this->rootDeliveryId($delivery, $byId);
                $stage = $this->stageFamily((string) ($delivery['control_type'] ?? 'unknown'));
                $districtKey = $history['district_key'] ?? strtolower((string) $history['district']);
                $matches = collect($issues)->filter(fn (array $issue): bool => $issue['_root_id'] === $rootId
                    && $issue['district_key'] === $districtKey && $issue['_stage'] === $stage)->keys();
                if ($matches->count() !== 1) {
                    continue;
                }

                $issueKey = $matches->first();
                foreach ($history['timeline'] ?? [] as $event) {
                    $eventId = (string) ($event['response_id'] ?? $event['source_message_id'] ?? $event['responded_at'] ?? '');
                    if ($eventId === '' || collect($issues[$issueKey]['timeline'])->contains(fn (array $existing): bool => (string) ($existing['response_id'] ?? $existing['source_message_id'] ?? $existing['responded_at'] ?? '') === $eventId)) {
                        continue;
                    }
                    $issues[$issueKey]['timeline'][] = $event;
                    if (in_array($event['status'] ?? '', ['problem', 'partial'], true)) {
                        $issues[$issueKey]['discovered_at'] ??= $event['responded_at'] ?? null;
                        $issues[$issueKey]['reason'] ??= $event['reason'] ?? null;
                        $issues[$issueKey]['source_url'] ??= $event['source_url'] ?? null;
                    }
                    if (($event['is_repeat_check'] ?? false) === true) {
                        $issues[$issueKey]['repeat_count']++;
                    }
                }
            }
        }

        foreach ($issues as &$issue) {
            usort($issue['timeline'], fn (array $a, array $b): int => strcmp((string) ($a['responded_at'] ?? ''), (string) ($b['responded_at'] ?? '')));
            $problems = collect($issue['timeline'])->filter(fn (array $event): bool => in_array($event['status'] ?? '', ['problem', 'partial'], true));
            $lastProblem = $problems->last();
            $confirmed = collect($issue['timeline'])->filter(fn (array $event): bool => ($event['status'] ?? '') === 'confirmed')->last();
            $issue['discovered_at'] = $problems->first()['responded_at'] ?? $issue['discovered_at'];
            $issue['reason'] = $problems->first()['reason'] ?? $issue['reason'];
            $issue['source_url'] = $problems->first()['source_url'] ?? $issue['source_url'];
            $issue['resolved_at'] = $confirmed !== null && ($lastProblem === null || strcmp((string) ($confirmed['responded_at'] ?? ''), (string) ($lastProblem['responded_at'] ?? '')) > 0)
                ? ($confirmed['responded_at'] ?? null) : null;
            $endAt = CarbonImmutable::parse($issue['resolved_at'] ?? $weekEnd->endOfDay()->toIso8601String(), 'Europe/Rome');
            $issue['elapsed_minutes'] = max(0, intdiv($endAt->timestamp - CarbonImmutable::parse($issue['discovered_at'])->timestamp, 60));
            $issue['stages'] = [$issue['_stage']];
            unset($issue['_root_id'], $issue['_stage']);
        }
        unset($issue);

        return array_values($issues);
    }

    private function rootDeliveryId(array $delivery, $byId): string
    {
        $id = (string) ($delivery['delivery_id'] ?? 'unknown');
        $parent = $delivery['trigger_delivery_id'] ?? null;
        $seen = [];
        while ($parent !== null && ! isset($seen[$id])) {
            $seen[$id] = true;
            $id = (string) $parent;
            $parent = $byId->get($id)['trigger_delivery_id'] ?? null;
        }

        return $id;
    }

    private function stageFamily(string $type): string
    {
        return match ($type) {
            'first_cleanings_started', 'first_cleanings_finishing' => 'Первые уборки',
            'second_cleanings_finishing' => 'Вторые уборки',
            'cleanings_completed' => 'Завершение уборок',
            'couriers_completed' => 'Доставки',
            'extra_payments_completed' => 'Доплаты',
            'schedule_checked' => 'Проверка расписания',
            default => ScheduledControlTypes::LABELS[$type] ?? $type,
        };
    }
}
