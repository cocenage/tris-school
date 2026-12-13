<?php

namespace App\Services;

use App\Models\ShiftDuty;
use App\Models\ShiftPlan;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\Tasks\ShiftPlanWork;
use App\Services\Tasks\DailyTaskSettings;
use App\Services\Telegram\ScheduledControlTypes;
use App\Services\Telegram\DailyFormTelegram;
use Illuminate\Support\Facades\Log;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ShiftPlanService
{
    public const DUTIES = [
        'duty' => 'Дежурство',
        'schedule' => 'В графике',
        'control' => 'В графике + контроль',
        'home' => 'Работа из дома',
        'office' => 'Работа в офисе',
        'admin' => 'Админ',
        'off' => 'Выходной',
    ];

    public const ACTIVITIES = [
        'schedule' => 'В графике',
        'duty' => 'Дежурство',
        'control' => 'Контроль',
        'coaching' => 'Коучинг',
        'admin' => 'Админ',
        'home' => 'Работа из дома',
        'office' => 'Работа в офисе',
        'training' => 'Обучение',
        'off' => 'Выходной',
    ];

    /** Late planning is limited to the current Rome calendar day and tomorrow. */
    public static function allowedDates(CarbonImmutable $now): array
    {
        $local = $now->setTimezone('Europe/Rome');

        return [$local->toDateString(), $local->addDay()->toDateString()];
    }

    public static function defaultDate(CarbonImmutable $now): string
    {
        [$today, $tomorrow] = self::allowedDates($now);

        return ShiftPlan::query()->whereDate('date', $today)->whereNotNull('published_at')->exists()
            ? $tomorrow : $today;
    }

    public function calendarStatuses(iterable $people, string $date): array
    {
        $people = collect($people);
        $day = CarbonImmutable::parse($date, 'Europe/Rome');
        $projection = app(EmployeeWorkCalendarService::class)->forEmployees($people, $day, $day);

        return $people->mapWithKeys(fn (User $person) => [
            $person->id => StaffDirectory::statusForDay($projection->get($person->id)?->get($date) ?? []),
        ])->all();
    }

    public static function activitiesFor(array $row): array
    {
        if (array_key_exists('activities', $row)) {
            return $row['activities'] ?? [];
        }

        return match ($row['duty'] ?? '') {
            'control' => ['schedule', 'control'],
            'off', '', 'unknown' => [],
            default => isset(self::ACTIVITIES[$row['duty']]) ? [$row['duty']] : [],
        };
    }

    public static function assignmentTitle(array $row): string
    {
        $activities = self::activitiesFor($row);
        if ($activities === []) {
            return isset($row['calendar_status'])
                ? StaffDirectory::statusLabel($row['calendar_status'])
                : (self::DUTIES[$row['duty'] ?? ''] ?? 'Не назначено');
        }

        return implode(' + ', array_map(fn ($key) => self::ACTIVITIES[$key] ?? $key, $activities));
    }

    public static function revision(ShiftPlan $plan): string
    {
        return hash('sha256', json_encode([$plan->id, $plan->assignments, $plan->tasks, $plan->telegram_text, $plan->published_at?->toISOString()], JSON_THROW_ON_ERROR));
    }

    public static function formatTelegram(string $date, array $assignments): string
    {
        $lines = [CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('d.m.y l')];
        foreach ($assignments as $row) {
            $districtLabels = array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts'] ?? []);
            $activities = self::activitiesFor($row);
            $title = self::assignmentTitle($row);
            if (in_array('duty', $activities, true) && $districtLabels !== []) {
                $parts = ['Дежурство '.implode(' + ', $districtLabels)];
                foreach (array_diff($activities, ['duty']) as $activity) {
                    $parts[] = $activity === 'admin' ? 'админ в этих зонах' : (self::ACTIVITIES[$activity] ?? $activity);
                }
                $title = implode(' + ', $parts);
            }
            $lines[] = '';
            $lines[] = DailyFormTelegram::person($row['name'], $row['telegram_username'] ?? null).' — '.$title;
            if (filled($row['note'] ?? null)) {
                $lines[] = $row['note'];
            }
        }

        return implode("\n", $lines);
    }

    public function publish(User $actor, string $date, array $assignments, ?string $revision = null, ?array $work = null): ShiftPlan
    {
        abort_unless(\App\Services\Tasks\DailyTaskSettings::canPlan($actor), 403);
        app(RolePreviewContext::class)->assertWritable();
        $data = Validator::make(compact('date', 'assignments'), [
            'date' => ['required', 'date_format:Y-m-d', 'in:'.implode(',', self::allowedDates(CarbonImmutable::now('Europe/Rome')))],
            'assignments' => ['present', 'array', 'max:50'],
            'assignments.*.user_id' => ['required', 'integer', 'distinct'],
            'assignments.*.activities' => ['present', 'array', 'max:9'],
            'assignments.*.activities.*' => ['string', 'in:'.implode(',', array_keys(self::ACTIVITIES))],
            'assignments.*.districts' => ['array', 'max:5'],
            'assignments.*.districts.*' => ['in:'.implode(',', array_keys(ScheduledControlTypes::DISTRICTS))],
            'assignments.*.note' => ['nullable', 'string', 'max:300'],
        ], ['date.in' => 'График доступен только на сегодня или завтра. Обновите страницу.'])->validate();

        $scope = DailyTaskSettings::subjectIds(DailyTaskSettings::PLAN);
        $people = DailyTaskSettings::subjects(DailyTaskSettings::PLAN, ['admin', 'supervisor'])->get()->keyBy('id');
        if ($people->isEmpty() && ($scope === null || empty($work))) {
            throw ValidationException::withMessages(['assignments' => 'Нет сотрудников или поручений для публикации.']);
        }
        $statuses = $this->calendarStatuses($people, $date);
        $previousRows = $revision !== null
            ? collect(ShiftPlan::query()->whereDate('date', $date)->first()?->assignments ?? [])->keyBy('user_id')
            : collect();
        $rows = [];
        $districts = [];
        if (count($data['assignments']) !== $people->count()) {
            throw ValidationException::withMessages(['assignments' => 'Состав сотрудников изменился. Обновите страницу.']);
        }
        foreach ($data['assignments'] as $row) {
            $id = (int) $row['user_id'];
            if (! $people->has($id)) {
                throw ValidationException::withMessages(['assignments' => 'Сотрудник недоступен. Обновите страницу.']);
            }
            $status = $statuses[$id] ?? 'unknown';
            $activities = array_values(array_unique($row['activities']));
            $off = in_array('off', $activities, true);
            $previousAdjustment = $previousRows->get($id)['calendar_adjustment_id'] ?? null;
            if ($previousAdjustment && $status === 'off') {
                $status = 'work'; // The plan's own adjustment can be revised; the locked calendar check follows.
            }
            if ($off && ($people[$id]->role !== 'supervisor' || $activities !== ['off'] || trim($row['note'] ?? '') === '')) {
                throw ValidationException::withMessages(['assignments' => 'Для выходного супервизора укажите причину и снимите другие назначения: '.$people[$id]->name.'.']);
            }
            if ($status !== 'work' && $activities !== []) {
                throw ValidationException::withMessages(['assignments' => 'График сотрудника '.$people[$id]->name.' изменился или не подтверждён. Обновите страницу.']);
            }
            if ($status === 'work' && $activities === []) {
                throw ValidationException::withMessages(['assignments' => 'Назначьте обязанности: '.$people[$id]->name.'.']);
            }
            $selected = in_array('duty', $activities, true) ? array_values(array_unique($row['districts'] ?? [])) : [];
            if (in_array('duty', $activities, true) && $selected === []) {
                throw ValidationException::withMessages(['assignments' => 'Укажите районы дежурного.']);
            }
            foreach ($selected as $district) {
                if (isset($districts[$district])) {
                    throw ValidationException::withMessages(['assignments' => 'У района может быть только один дежурный.']);
                }
                $districts[$district] = $id;
            }
            $legacyDuty = in_array('duty', $activities, true) ? 'duty' : ($activities[0] ?? ($status === 'unknown' ? 'unknown' : 'off'));
            $rows[$id] = [
                'user_id' => $id, 'name' => $people[$id]->name,
                'telegram_username' => $people[$id]->telegram_username,
                'duty' => $legacyDuty, 'activities' => $activities, 'calendar_status' => $off ? 'off' : $status,
                'districts' => $selected, 'note' => trim($row['note'] ?? ''),
            ];
        }

        $workService = app(ShiftPlanWork::class);
        $telegramText = self::formatTelegram($date, $rows);

        $plan = Model::withoutEvents(fn () => DB::transaction(function () use ($actor, $date, $rows, $districts, $telegramText, $revision, $workService, $work, $scope, $people): ShiftPlan {
            $plan = ShiftPlan::query()->whereDate('date', $date)->lockForUpdate()->first();
            if (($plan === null && $revision !== null) || ($plan !== null && ($revision === null || ! hash_equals(self::revision($plan), $revision)))) {
                throw ValidationException::withMessages(['date' => 'План изменился. Откройте актуальную версию заново.']);
            }

            if ($scope !== null && $plan !== null) {
                foreach ($plan->assignments ?? [] as $assignment) {
                    if (! isset($rows[(int) $assignment['user_id']])) {
                        throw ValidationException::withMessages(['assignments' => 'Состав опубликованного графика изменился. Верните прежний состав перед редактированием, чтобы не потерять назначения.']);
                    }
                }
            }

            $previousDistricts = [];
            foreach ($plan?->assignments ?? [] as $assignment) {
                foreach ($assignment['districts'] ?? [] as $district) {
                    $previousDistricts[$district] = (int) $assignment['user_id'];
                }
            }

            // Only replace duties owned by this plan; preserve independent OKS assignments.
            $existing = ShiftDuty::query()->whereDate('date', $date)->lockForUpdate()->get()->keyBy('district_key');
            foreach ($previousDistricts as $district => $id) {
                if (! $existing->has($district) || (int) $existing[$district]->user_id !== $id) {
                    throw ValidationException::withMessages(['assignments' => 'Назначения ОКС изменились после публикации. Согласуйте их перед сохранением.']);
                }
            }
            foreach ($existing as $district => $duty) {
                if (isset($previousDistricts[$district])) {
                    continue;
                }
                if ($scope !== null && ! in_array((int) $duty->user_id, $scope, true) && ! isset($districts[$district])) {
                    continue; // An independent duty outside this form's scope must remain untouched.
                }
                if (($districts[$district] ?? null) !== (int) $duty->user_id) {
                    throw ValidationException::withMessages(['assignments' => 'Назначения отличаются от сохранённых назначений ОКС. Согласуйте их перед сохранением.']);
                }
            }

            $prior = collect($plan?->assignments ?? [])->keyBy('user_id');
            $calendar = app(\App\Services\Calendar\EmployeeWorkCalendarManagementService::class);
            foreach ($rows as $id => &$row) {
                $previousId = isset($prior[$id]['calendar_adjustment_id']) ? (int) $prior[$id]['calendar_adjustment_id'] : null;
                $off = in_array('off', $row['activities'], true);
                if (! $off && $previousId === null) {
                    continue;
                }
                $adjustmentId = $calendar->syncShiftPlanDayOff($people[$id], $date, $actor, $off, $row['note'], $previousId);
                if ($adjustmentId !== null) {
                    $row['calendar_adjustment_id'] = $adjustmentId;
                }
            }
            unset($row);
            $normalized = $work === null ? null : $workService->normalize($actor, $date, $work);
            if ($normalized === null) {
                $offIds = collect($rows)->filter(fn ($row) => in_array('off', $row['activities'], true))->pluck('user_id')->all();
                foreach (ShiftPlanWork::rows($plan) as $existingWork) {
                    if (array_intersect($offIds, $existingWork['assignees'] ?? [])) {
                        throw ValidationException::withMessages(['work' => 'Снимите поручения с супервизора, которому назначен выходной.']);
                    }
                }
            }

            if ($plan === null) {
                $plan = ShiftPlan::create([
                    'date' => $date, 'published_by' => $actor->id, 'assignments' => array_values($rows),
                    'tasks' => [], 'telegram_text' => $telegramText, 'published_at' => now(),
                ]);
            }
            foreach ($previousDistricts as $district => $id) {
                if (! isset($districts[$district])) {
                    $existing[$district]->delete();
                }
            }
            foreach ($districts as $district => $id) {
                if ($existing->has($district)) {
                    if ((int) $existing[$district]->user_id !== $id) {
                        $existing[$district]->update(['user_id' => $id]);
                    }
                } else {
                    ShiftDuty::create(['date' => $date, 'district_key' => $district, 'user_id' => $id]);
                }
            }

            $tasks = $normalized === null ? ($plan->tasks ?? []) : $workService->sync($plan, $actor, $date, $normalized);
            $plan->tasks = $tasks;
            $tasks = $workService->sync($plan, $actor, $date, ShiftPlanWork::activityRows($rows), ShiftPlanWork::ACTIVITY_SOURCE);
            $workLines = ShiftPlanWork::telegramLines(array_values(array_filter($tasks, fn ($row) => is_array($row) && ($row['source'] ?? null) === 'shift-work-v2')));
            $plan->update([
                'assignments' => array_values($rows),
                'tasks' => $tasks,
                'telegram_text' => $telegramText.($workLines ? "\n\nПоручения\n".implode("\n", $workLines) : ''),
                'published_at' => $plan->published_at ?? now(),
            ]);

            return $plan;
        }));

        DB::afterCommit(function () use ($plan): void {
            try {
                app(DailyFormTelegram::class)->send('shift_plan', 'ShiftPlan', (int) $plan->id, $plan->telegram_text);
            } catch (\Throwable $exception) {
                report($exception);
                Log::warning('Shift plan saved, but Telegram delivery is not confirmed.', ['plan_id' => $plan->id]);
            }
        });

        return $plan;
    }

}
