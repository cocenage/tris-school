<?php

namespace App\Services\Forms;

use App\Models\DayOffRequest;
use App\Models\DayOffRequestDay;
use App\Models\FeedbackSuggestion;
use App\Models\FeedbackSuggestionDecision;
use App\Models\InventoryRequest;
use App\Models\InventoryRequestLine;
use App\Models\SalaryQuestion;
use App\Models\SalaryQuestionDecision;
use App\Models\ScheduleQuestion;
use App\Models\ScheduleQuestionDecision;
use App\Models\StaffFormAttachmentSync;
use App\Models\StructuredRequestDecision;
use App\Models\VacationRequest;
use App\Models\VacationRequestDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

final class StaffRequestStatistics
{
    private const TYPES = [
        'inventory' => ['Инвентарь', InventoryRequest::class, 'inventory-requests', InventoryRequestLine::class, 'inventory_request_id'],
        'day_off' => ['Выходные', DayOffRequest::class, 'day-off-requests', DayOffRequestDay::class, 'day_off_request_id'],
        'vacation' => ['Отпуск', VacationRequest::class, 'vacation-requests', VacationRequestDay::class, 'vacation_request_id'],
        'salary' => ['Зарплата', SalaryQuestion::class, 'salary-questions', SalaryQuestionDecision::class, 'salary_question_id'],
        'schedule' => ['График', ScheduleQuestion::class, 'schedule-questions', ScheduleQuestionDecision::class, 'schedule_question_id'],
        'feedback' => ['Обратная связь', FeedbackSuggestion::class, 'feedback-suggestions', FeedbackSuggestionDecision::class, 'feedback_suggestion_id'],
    ];

    public static function bucket(string $status): string
    {
        return match ($status) {
            'pending', 'in_progress' => 'open',
            'approved', 'issued' => 'approved',
            'partially_approved', 'partially_issued' => 'partial',
            'rejected', 'cancelled' => 'rejected',
            'reviewed', 'closed' => 'reviewed',
            default => 'other',
        };
    }

    public function report(string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from, 'Europe/Rome')->startOfDay()->setTimezone(config('app.timezone'));
        $end = CarbonImmutable::parse($to, 'Europe/Rome')->addDay()->startOfDay()->setTimezone(config('app.timezone'));
        $rows = [];
        $totals = array_fill_keys(['total', 'open', 'approved', 'partial', 'rejected', 'reviewed', 'other', 'versions'], 0);
        foreach (self::TYPES as $kind => [$label, $model, $resource, $detailModel, $foreignKey]) {
            $requests = $model::query()->where('created_at', '>=', $start)->where('created_at', '<', $end);
            $counts = array_fill_keys(array_keys($totals), 0);
            foreach ((clone $requests)->selectRaw('status, count(*) as aggregate')->groupBy('status')->get() as $item) {
                $n = (int) $item->aggregate;
                $counts[self::bucket((string) $item->status)] += $n;
                $counts['total'] += $n;
            }
            $ids = (clone $requests)->select('id');
            $structured = in_array($kind, ['inventory', 'day_off', 'vacation'], true);
            if ($structured) {
                $history = StructuredRequestDecision::query()->where('kind', $kind)->whereIn('request_id', clone $ids);
                $reasonQuery = $detailModel::query()->whereIn($foreignKey, clone $ids)
                    ->whereIn('status', ['rejected', 'cancelled', 'partially_approved', 'partially_issued']);
                $unit = $kind === 'inventory' ? 'позиции' : 'даты';
            } else {
                $history = $detailModel::query()->whereIn($foreignKey, clone $ids);
                $reasonQuery = (clone $requests)->where('status', 'rejected');
                $unit = 'заявки';
            }
            $counts['versions'] = $history->count();
            $reasonsTotal = (clone $reasonQuery)->count();
            $withoutReason = (clone $reasonQuery)->where(fn ($query) => $query->whereNull('admin_comment')->orWhereRaw("TRIM(admin_comment) = ''"))->count();
            $reasons = (clone $reasonQuery)->whereNotNull('admin_comment')->whereRaw("TRIM(admin_comment) <> ''")
                ->selectRaw('TRIM(admin_comment) as reason, count(*) as aggregate')
                ->groupByRaw('TRIM(admin_comment)')->orderByDesc('aggregate')->orderBy('reason')->limit(10)->get()
                ->map(fn ($row) => ['reason' => $row->reason, 'count' => (int) $row->aggregate])->all();
            $rows[] = ['kind' => $kind, 'label' => $label, 'url' => url('/admin/'.$resource),
                ...$counts, 'reason_unit' => $unit, 'reason_total' => $reasonsTotal,
                'without_reason' => $withoutReason, 'reasons' => $reasons];
            foreach ($totals as $key => $unused) {
                $totals[$key] += $counts[$key];
            }
        }
        $issues = [];
        $issueCount = 0;
        if (Schema::hasTable('staff_form_attachment_syncs')) {
            $attention = StaffFormAttachmentSync::query()->where('state', 'attention')->whereIn('kind', ['salary', 'schedule', 'feedback']);
            $issueCount = (clone $attention)->count();
            $issues = $attention->latest('updated_at')->limit(20)->get()->map(fn ($sync) => [
                'label' => self::TYPES[$sync->kind][0] ?? $sync->kind,
                'id' => $sync->request_id, 'error' => $sync->last_error,
                'url' => url('/admin/'.self::TYPES[$sync->kind][2].'/'.$sync->request_id.'/edit'),
            ])->all();
        }
        return ['rows' => $rows, 'totals' => $totals, 'issues' => $issues, 'issue_count' => $issueCount];
    }
}
