<?php

namespace App\Services\Analytics;

use App\Models\Apartment;
use App\Models\Coaching;
use App\Models\ControlResponse;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Read-only management report. Dates refer to the inspection, not upload time. */
final class CompanyQualityStatistics
{
    public function report(User $viewer, CarbonImmutable $from, CarbonImmutable $through): array
    {
        abort_unless($viewer->isAdmin() && $viewer->isApproved(), 403);
        if ($through->lt($from) || $from->diffInDays($through) > 89) {
            throw ValidationException::withMessages(['period' => 'Период не должен превышать 90 дней.']);
        }

        $controls = $this->controls($from, $through);
        $days = (int) $from->diffInDays($through) + 1;
        $previous = $this->controls($from->subDays($days), $from->subDay(), false);
        $summary = $this->summarize($controls);
        $previousSummary = $this->summarize($previous);
        $summary['difference'] = $summary['average'] === null || $previousSummary['average'] === null
            ? null : round($summary['average'] - $previousSummary['average'], 1);

        // This denominator is today's active roster, not reconstructed historical employment.
        $cleaners = User::query()->activeStaff()->where('role', 'cleaner')
            ->where(fn ($q) => $q->whereNull('work_started_at')->orWhereDate('work_started_at', '<=', $through->toDateString()))
            ->orderBy('name')->get(['id', 'name', 'work_started_at']);
        $checked = $controls->pluck('cleaner_id')->filter()->unique();
        $unchecked = $cleaners->reject(fn (User $user) => $checked->contains($user->id))->values();
        $summary['eligible'] = $cleaners->count();
        $summary['checked'] = $cleaners->count() - $unchecked->count();
        $summary['coverage'] = $cleaners->isEmpty() ? null : round(100 * $summary['checked'] / $cleaners->count(), 1);

        $coachings = Schema::hasTable('coachings')
            ? Coaching::query()->where('status', 'sent')
                ->whereRaw('COALESCE(inspection_date, sent_at, created_at) >= ?', [$from->toDateString()])
                ->whereRaw('COALESCE(inspection_date, sent_at, created_at) < ?', [$through->addDay()->toDateString()])
                ->get(['id', 'user_id', 'supervisor_id'])
            : null;
        $summary['coachings'] = $coachings?->count();

        $bySupervisor = $controls->groupBy(fn ($record) => $record->supervisor_id ?? 0);
        $coachingAuthors = $coachings?->groupBy(fn ($record) => $record->supervisor_id ?? 0) ?? collect();
        $supervisors = User::query()->activeStaff()->where('role', 'supervisor')->pluck('id');
        $authorIds = $supervisors->concat($bySupervisor->keys())->concat($coachingAuthors->keys())->unique()->values();
        $names = User::query()->whereIn('id', $authorIds)->pluck('name', 'id');
        $authors = $authorIds->map(function ($id) use ($bySupervisor, $coachingAuthors, $coachings, $names) {
            $rows = $bySupervisor->get($id, collect());
            $coachingRows = $coachingAuthors->get($id, collect());

            return [
                'name' => $names->get($id) ?? 'Автор не указан',
                ...$this->summarize($rows),
                'checked' => $rows->pluck('cleaner_id')->filter()->unique()->count(),
                'coachings' => $coachings === null ? null : $coachingRows->count(),
                'latest' => $rows->max('report_date'),
                'id' => $id,
            ];
        })->sortByDesc('count')->values();

        $districtNames = Apartment::districtOptions();
        $districts = $controls->groupBy(fn ($record) => $record->apartment?->district ?: '__unknown')
            ->map(fn ($rows, $key) => [
                'name' => $key === '__unknown' ? 'Район не указан' : ($districtNames[$key] ?? $key),
                ...$this->summarize($rows),
            ])->values();

        // Display configured districts even when they have no controls; a missing score stays null.
        foreach ($districtNames as $key => $name) {
            if (! $controls->contains(fn ($record) => $record->apartment?->district === $key)) {
                $districts->push(['name' => $name, ...$this->summarize(collect())]);
            }
        }

        $apartments = $controls->groupBy(fn ($record) => $record->apartment_id ?? 0)
            ->map(fn ($rows, $id) => [
                'id' => $id,
                'name' => $rows->first()->apartment?->name ?? 'Квартира не указана',
                ...$this->summarize($rows),
            ])->sortByDesc('errors')->values();

        $daily = $controls->groupBy(fn ($record) => substr((string) $record->report_date, 0, 10));

        return [
            'summary' => $summary,
            'daily' => collect(range(0, $days - 1))->map(function ($offset) use ($from, $daily) {
                $date = $from->addDays($offset)->toDateString();
                return ['date' => $date, ...$this->summarize($daily->get($date, collect()))];
            }),
            'authors' => $authors,
            'districts' => $districts,
            'apartments' => $apartments,
            'unchecked' => $unchecked,
            'errors' => $this->errorBreakdown($controls),
            'recent' => $controls->take(30),
        ];
    }

    private function controls(CarbonImmutable $from, CarbonImmutable $through, bool $details = true): Collection
    {
        $date = 'COALESCE(inspection_date, cleaning_date, sent_at, created_at)';
        $columns = ['id', 'control_id', 'cleaner_id', 'supervisor_id', 'apartment_id', 'result_zone',
            'score_percent', 'total_points', 'max_points', 'errors_count', 'has_critical_failure'];
        if ($details) {
            $columns = [...$columns, 'schema_snapshot', 'responses'];
        }

        return ControlResponse::query()->select($columns)->selectRaw($date.' AS report_date')
            ->where('status', ControlResponse::STATUS_SENT)
            ->whereRaw($date.' >= ?', [$from->toDateString()])
            ->whereRaw($date.' < ?', [$through->addDay()->toDateString()])
            ->when($details, fn ($query) => $query->with(['cleaner:id,name', 'apartment:id,name,district']))
            ->orderByDesc('report_date')->orderByDesc('id')->get();
    }

    public function summarize(Collection $controls): array
    {
        $scored = $controls->filter(fn ($record) => $record->max_points > 0);
        $average = $scored->avg(fn ($record) => $record->score_percent ?? 100 * $record->total_points / $record->max_points);
        $zones = $controls->countBy(fn ($record) => in_array($record->result_zone, ['green', 'yellow', 'red'], true)
            ? $record->result_zone : 'unknown');

        return [
            'count' => $controls->count(),
            'scored' => $scored->count(),
            'average' => $average === null ? null : round($average, 1),
            'zones' => array_replace(array_fill_keys(['green', 'yellow', 'red', 'unknown'], 0), $zones->all()),
            'errors' => $controls->whereNotNull('errors_count')->sum('errors_count'),
            'error_samples' => $controls->whereNotNull('errors_count')->count(),
            'critical' => $controls->where('has_critical_failure', true)->count(),
        ];
    }

    public function errorBreakdown(Collection $controls): array
    {
        $groups = [];
        $analyzed = 0;
        foreach ($controls as $record) {
            if (empty($record->schema_snapshot) || empty($record->responses) || $record->errors_count === null) {
                continue;
            }
            // Historical schema only. Do not infer errors using a newer checklist.
            $errors = ControlResponse::analyzeAnswers($record->schema_snapshot, $record->responses)['errors'];
            if (count($errors) !== (int) $record->errors_count) {
                continue;
            }
            $analyzed++;
            foreach ($errors as $error) {
                $room = trim($error['room_title']);
                $question = trim($error['question']);
                $key = hash('sha256', json_encode([$record->control_id, mb_strtolower($room), mb_strtolower($question)]));
                $groups[$key] ??= ['room' => $room, 'question' => $question, 'count' => 0, 'critical' => 0, 'examples' => [], 'control_id' => $record->control_id];
                $groups[$key]['count']++;
                $groups[$key]['critical'] += (int) $error['is_critical'];
                if (count($groups[$key]['examples']) < 3 && ! in_array($record->id, $groups[$key]['examples'], true)) {
                    $groups[$key]['examples'][] = $record->id;
                }
            }
        }

        return ['analyzed' => $analyzed, 'total' => $controls->count(),
            'rows' => collect($groups)->sortByDesc('count')->values()];
    }
}
