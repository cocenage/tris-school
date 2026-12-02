<?php

namespace App\Services\Forms;

use App\Models\DayOffRequest;
use App\Models\FeedbackSuggestion;
use App\Models\InventoryRequest;
use App\Models\SalaryQuestion;
use App\Models\ScheduleQuestion;
use App\Models\StaffTextQuestion;
use App\Models\VacationRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Read model shared by employee cards and management statistics.
 * Approval is not evidence of physical fulfillment or employee confirmation.
 */
final class RequestLifecycle
{
    public const TYPES = [
        'inventory' => [InventoryRequest::class, 'Инвентарь'],
        'salary' => [SalaryQuestion::class, 'Зарплата'],
        'day_off' => [DayOffRequest::class, 'Выходные'],
        'vacation' => [VacationRequest::class, 'Отпуск'],
        'schedule' => [ScheduleQuestion::class, 'График'],
        'feedback' => [FeedbackSuggestion::class, 'Обратная связь'],
    ];

    private const TERMINAL = ['approved', 'partially_approved', 'rejected', 'issued', 'partially_issued', 'cancelled', 'reviewed', 'closed'];

    public static function relations(string $kind): array
    {
        return match ($kind) {
            'inventory' => ['lines'],
            'day_off', 'vacation' => ['days'],
            default => ['decisions'],
        };
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        return filled($value) ? CarbonImmutable::parse($value) : null;
    }

    public function describe(Model $request, string $kind): array
    {
        if ($kind === 'apartment_access') {
            $completed = in_array($request->status, ['approved', 'rejected'], true);
            $answered = self::date($request->answered_at);
            return [
                'stage' => $completed ? 'completed' : 'pending', 'completed' => $completed,
                'resolution' => $completed ? ($request->status === 'approved' ? 'positive' : 'negative') : null,
                'result_status' => $completed ? $request->status : null,
                'label' => match ($request->status) {'approved' => 'Доступ одобрен', 'rejected' => 'Отказано', default => 'На рассмотрении'},
                'tone' => match ($request->status) {'approved' => 'green', 'rejected' => 'red', default => 'blue'},
                'submitted_at' => self::date($request->created_at), 'first_response_at' => $answered,
                'started_at' => null, 'resolved_at' => $completed ? $answered : null,
                'resolved_by' => $request->reviewed_by, 'latest_response_at' => $answered,
                'total_rows' => 0, 'approved_rows' => 0, 'processed_rows' => 0,
            ];
        }
        $status = (string) $request->status;
        $submitted = self::date($request->submitted_at ?? $request->created_at);
        $structured = !($request instanceof StaffTextQuestion);
        $request->loadMissing(self::relations($kind));
        $rows = $structured ? ($kind === 'inventory' ? $request->lines : $request->days) : collect();
        $history = $structured ? collect() : $request->decisions->sortBy('version')->values();
        $unfinishedRows = $structured && $rows->contains(fn ($row) => ! in_array($row->status, self::TERMINAL, true));
        $completed = in_array($status, self::TERMINAL, true) && ! $unfinishedRows;
        $processedRows = $rows->filter(fn ($row) => in_array($row->status, self::TERMINAL, true));
        $stage = $completed ? 'completed' : ($status === 'in_progress' || $processedRows->isNotEmpty() ? 'in_progress' : 'pending');

        $firstResponse = null;
        $started = null;
        $resolved = null;
        $resolvedBy = null;
        $latestResponse = null;

        if ($structured) {
            $field = $kind === 'inventory' ? 'processed_at' : 'reviewed_at';
            $actorField = $kind === 'inventory' ? 'processed_by' : 'reviewed_by';
            $latestResponse = self::date($request->answered_at);
            if ((int) $request->telegram_review_version === 1) {
                // Compact review writes a single final response atomically.
                $firstResponse = $latestResponse;
            }
            if ($completed) {
                $resolved = self::date($request->{$field}) ?? $latestResponse;
                $resolvedBy = $request->{$actorField};
                // Older per-row review paths did not necessarily update the parent.
                if ($rows->isNotEmpty() && $rows->every(fn ($row) => filled($row->{$field}))) {
                    $last = $rows->sortByDesc(fn ($row) => self::date($row->{$field})->getTimestamp())->first();
                    $lastDate = self::date($last->{$field});
                    if ($resolved === null || $lastDate->gt($resolved)) {
                        $resolved = $lastDate;
                        $actors = $rows->filter(fn ($row) => self::date($row->{$field})->eq($lastDate))->pluck($actorField)->unique();
                        $resolvedBy = $actors->count() === 1 ? $actors->first() : null;
                    }
                }
            }
        } else {
            $firstResponse = (int) $history->first()?->version === 1
                ? self::date($history->first()->created_at) : null;
            $started = self::date($history->firstWhere('status', 'in_progress')?->created_at);
            $latestResponse = self::date($request->answered_at ?? $request->reviewed_at);
            $last = $history->last();
            if ($completed) {
                $matching = $last && $last->status === $status;
                $resolved = $matching ? self::date($last->created_at) : $latestResponse;
                $resolvedBy = $matching ? $last->reviewer_id : $request->reviewed_by;
            }
            // A legacy last-answer timestamp cannot establish when the first answer occurred.
        }

        $outcome = $completed ? match ($status) {
            'approved', 'issued' => 'positive',
            'partially_approved', 'partially_issued' => 'partial',
            'rejected' => 'negative',
            'reviewed' => 'reviewed',
            'cancelled' => 'cancelled',
            default => 'unknown',
        } : null;

        $label = match (true) {
            !$completed && $stage === 'in_progress' => 'В работе',
            !$completed => 'На рассмотрении',
            $kind === 'inventory' && $status === 'approved' => 'Инвентарь согласован',
            $kind === 'inventory' && $status === 'partially_approved' => 'Инвентарь согласован частично',
            $kind === 'inventory' && $status === 'issued' => 'Инвентарь выдан',
            $kind === 'inventory' && $status === 'partially_issued' => 'Инвентарь выдан частично',
            $kind === 'inventory' && $status === 'cancelled' => 'Выдача отменена',
            in_array($kind, ['salary', 'schedule'], true) && $status === 'approved' => 'Вопрос решён',
            $status === 'approved' => 'Одобрено',
            $status === 'partially_approved' => 'Частично одобрено',
            $status === 'rejected' => 'Отказано',
            $status === 'reviewed' => 'Рассмотрено',
            $status === 'cancelled' => 'Отменено',
            default => 'Закрыто',
        };

        return [
            'stage' => $stage,
            'completed' => $completed,
            'resolution' => $outcome,
            'result_status' => $completed ? $status : null,
            'label' => $label,
            'tone' => match ($outcome) {
                'positive' => 'green', 'partial' => 'orange', 'negative' => 'red',
                'reviewed', 'cancelled', 'unknown' => 'neutral', default => 'blue',
            },
            'submitted_at' => $submitted,
            'first_response_at' => $firstResponse,
            'started_at' => $started,
            'resolved_at' => $resolved,
            'resolved_by' => $resolvedBy,
            'latest_response_at' => $latestResponse,
            'total_rows' => $rows->count(),
            'approved_rows' => $rows->whereIn('status', ['approved', 'issued'])->count(),
            'processed_rows' => $processedRows->count(),
        ];
    }

    /** Cohort of requests submitted in the selected period; state is current. */
    public function report(CarbonImmutable $from, CarbonImmutable $through): array
    {
        $summaries = [];
        $all = collect();
        foreach (self::TYPES as $kind => [$model, $label]) {
            $records = collect();
            $usesSubmittedAt = in_array($kind, ['day_off', 'inventory'], true);
            $column = $usesSubmittedAt ? 'submitted_at' : 'created_at';
            $range = [$from->startOfDay(), $through->endOfDay()];
            $model::query()->with(self::relations($kind))
                ->where(function ($query) use ($column, $range, $usesSubmittedAt) {
                    $query->whereBetween($column, $range);
                    if ($usesSubmittedAt) {
                        $query->orWhere(fn ($fallback) => $fallback->whereNull($column)->whereBetween('created_at', $range));
                    }
                })
                ->chunkById(200, function ($requests) use ($kind, $records) {
                    foreach ($requests as $request) {
                        $records->push($this->describe($request, $kind));
                    }
                });
            $summaries[$kind] = ['label' => $label, ...$this->summarize($records)];
            $all = $all->concat($records);
        }
        return ['total' => $this->summarize($all), 'categories' => $summaries];
    }

    public function summarize(Collection $records): array
    {
        $completed = $records->where('completed', true);
        $duration = static function (Collection $items, string $field): array {
            $minutes = $items->filter(fn ($item) => $item['submitted_at'] && $item[$field]
                && $item[$field]->gte($item['submitted_at']))
                ->map(fn ($item) => $item['submitted_at']->diffInMinutes($item[$field]));
            return ['minutes' => $minutes->isEmpty() ? null : (int) round($minutes->avg()), 'count' => $minutes->count()];
        };
        return [
            'received' => $records->count(),
            'completed' => $completed->count(),
            'active' => $records->count() - $completed->count(),
            'outcomes' => $completed->countBy('resolution')->all(),
            'result_statuses' => $completed->countBy('result_status')->all(),
            'first_response' => $duration($records, 'first_response_at'),
            'resolution_time' => $duration($completed, 'resolved_at'),
        ];
    }
}
