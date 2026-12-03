<?php

namespace App\Services\Analytics;

use App\Filament\Resources\ControlResponses\ControlResponseResource;
use App\Models\Coaching;
use App\Models\ControlResponse;
use App\Models\User;
use App\Services\Authorization\SupervisorPanelAccess;
use App\Services\Controls\CoachingControlLinks;
use App\Services\RolePreviewContext;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

final class SupervisorQualityWorkspace
{
    public function __construct(private readonly AcademyAnalytics $analytics) {}

    public function snapshot(User $viewer, CarbonImmutable $today): array
    {
        abort_unless(Filament::getCurrentPanel()?->getId() === 'education'
            && (int) auth()->id() === (int) $viewer->id
            && app(SupervisorPanelAccess::class)->canUseSupervisorPanel($viewer)
            && ! app(RolePreviewContext::class)->isActive()
            && Gate::forUser($viewer)->allows('view-academy-analytics')
            && ControlResponseResource::canViewAny(), 403);

        $from = $today->subDays(29);
        $date = "COALESCE(NULLIF(CAST(inspection_date AS TEXT), ''), NULLIF(CAST(cleaning_date AS TEXT), ''), NULLIF(CAST(sent_at AS TEXT), ''), CAST(created_at AS TEXT))";
        $controls = ControlResponseResource::getEloquentQuery()
            ->select(['id', 'cleaner_id', 'apartment_id', 'result_zone', 'schema_snapshot', 'responses', 'status'])
            ->selectRaw($date.' AS report_date')
            ->where('status', ControlResponse::STATUS_SENT)
            ->whereRaw($date.' >= ?', [$from->toDateString()])
            ->whereRaw($date.' < ?', [$today->addDay()->toDateString()])
            ->with(['cleaner:id,name,role,status,is_active', 'apartment:id,name'])
            ->orderByDesc('report_date')->orderByDesc('id')->get();

        // No assumption that missing coaching data means nobody has been coached.
        $coachingAvailable = Schema::hasTable('coachings') && Schema::hasColumn('coachings', 'control_response_ids');
        $linked = $coachingAvailable
            ? Coaching::query()->where('status', 'sent')->whereNotNull('control_response_ids')
                ->whereIn('user_id', $controls->pluck('cleaner_id')->filter()->unique()->values())
                ->get(['user_id', 'control_response_ids'])
                ->flatMap(fn (Coaching $coaching): array => array_map(
                    fn (int $id): string => $coaching->user_id.':'.$id,
                    CoachingControlLinks::ids($coaching->control_response_ids),
                ))->unique()->values()->all()
            : [];

        $signals = self::summarize($controls, $linked, $coachingAvailable, $viewer);
        // Keep the existing analytics permission scope: supervisors see their own trend.
        $current = $this->analytics->qualitySummary($this->analytics->quality($viewer, $today->subDays(6), $today));
        $previous = $this->analytics->qualitySummary($this->analytics->quality($viewer, $today->subDays(13), $today->subDays(7)));

        return $signals + [
            'from' => $from->toDateString(),
            'through' => $today->toDateString(),
            'trend' => $current,
            'previous' => $previous,
            'difference' => $current['average'] !== null && $previous['average'] !== null
                ? $current['average'] - $previous['average'] : null,
            'trend_label' => $viewer->isAdmin() ? 'Все проведённые контроли' : 'Мои проведённые контроли',
            'coaching_available' => $coachingAvailable,
        ];
    }

    /** Derive evidence only from completed controls; no new scoring or persistent employee status. */
    public static function summarize(Collection $controls, array $linked, bool $coachingAvailable, User $viewer): array
    {
        $controls = $controls->filter(fn (ControlResponse $control): bool => $control->status === ControlResponse::STATUS_SENT)
            ->sortByDesc(fn (ControlResponse $control): array => [(string) $control->report_date, (int) $control->id])->values();
        $flags = [];
        $repeatCount = 0;
        $recheckCount = 0;
        $flaggedControls = 0;
        $coaching = [];
        $seenEmployees = [];
        $linkedKeys = array_fill_keys($linked, true);

        foreach ($controls as $control) {
            $errors = in_array($control->result_zone, ['yellow', 'red'], true)
                ? ControlResponse::analyzeAnswers($control->schema_snapshot ?? [], $control->responses ?? [])['errors']
                : [];
            $repeat = 0;
            $recheck = 0;
            $findings = [];
            foreach ($errors as $error) {
                $corrective = data_get($control->responses, $error['room_index'].'.'.$error['question_index'].'.corrective', []);
                $isRepeat = ($corrective['repeats'] ?? null) === true;
                $needsRecheck = ($corrective['recheck'] ?? null) === true;
                if (! $isRepeat && ! $needsRecheck) {
                    continue;
                }
                $repeat += (int) $isRepeat;
                $recheck += (int) $needsRecheck;
                $findings[] = [
                    'label' => $error['room_title'].' · '.$error['question'],
                    'repeat' => $isRepeat,
                    'recheck' => $needsRecheck,
                ];
            }
            $repeatCount += $repeat;
            $recheckCount += $recheck;
            if ($findings !== []) {
                $flaggedControls++;
                if (count($flags) < 5) {
                    $flags[] = self::row($control) + [
                        'findings' => array_slice($findings, 0, 3),
                        'finding_count' => count($findings),
                    ];
                }
            }

            // Only the latest evaluated control for an employee can trigger this suggestion.
            // A linked, sent coaching suppresses that suggestion; a draft does not.
            if (! $control->cleaner_id || ! in_array($control->result_zone, ['green', 'yellow', 'red'], true)
                || isset($seenEmployees[$control->cleaner_id])) {
                continue;
            }
            $seenEmployees[$control->cleaner_id] = true;
            if ($coachingAvailable && ($control->result_zone === 'red' || $repeat > 0 || $recheck > 0)
                && ! isset($linkedKeys[$control->cleaner_id.':'.$control->id])
                && app(CoachingControlLinks::class)->canCreateFrom($viewer, $control)) {
                $coaching[] = self::row($control) + [
                    'reason' => implode(' · ', array_filter([
                        $control->result_zone === 'red' ? 'Красная зона' : null,
                        $repeat > 0 ? 'Повторных ошибок: '.$repeat : null,
                        $recheck > 0 ? 'Отмечен повторный контроль' : null,
                    ])),
                    'coaching_url' => route('page-coachings.create', ['control_response' => $control->id]),
                ];
            }
        }

        $apartments = $controls->filter(fn (ControlResponse $control): bool => $control->apartment_id && $control->apartment)
            ->groupBy('apartment_id')->map(function (Collection $rows): ?array {
                $bad = $rows->filter(fn (ControlResponse $control): bool => in_array($control->result_zone, ['red', 'yellow'], true));
                if ($bad->isEmpty()) {
                    return null;
                }
                $red = $bad->where('result_zone', 'red')->count();
                $latest = $bad->first();

                return [
                    'name' => $latest->apartment->name,
                    'red' => $red,
                    'yellow' => $bad->count() - $red,
                    'total' => $rows->filter(fn (ControlResponse $control): bool => in_array($control->result_zone, ['red', 'yellow', 'green'], true))->count(),
                    'last_url' => route('page-profile.checks.result', $latest->id),
                    'apartment_id' => $latest->apartment_id,
                ];
            })->filter()->sortByDesc(fn (array $row): array => [$row['red'], $row['yellow']])->values();

        return [
            'flags' => $flags,
            'repeat_count' => $repeatCount,
            'recheck_count' => $recheckCount,
            'flagged_controls' => $flaggedControls,
            'coaching' => array_slice($coaching, 0, 5),
            'coaching_count' => count($coaching),
            'apartments' => $apartments->take(5)->all(),
            'apartment_count' => $apartments->count(),
        ];
    }

    private static function row(ControlResponse $control): array
    {
        return [
            'employee' => $control->cleaner?->name ?? 'Сотрудник недоступен',
            'apartment' => $control->apartment?->name ?? 'Квартира не указана',
            'date' => substr((string) $control->report_date, 0, 10),
            'control_url' => route('page-profile.checks.result', $control->id),
        ];
    }
}
