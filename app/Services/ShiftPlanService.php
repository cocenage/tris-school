<?php

namespace App\Services;

use App\Models\ShiftDuty;
use App\Models\ShiftPlan;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\Tasks\ShiftPlanWork;
use App\Services\Tasks\DailyTaskSettings;
use App\Services\Telegram\ScheduledControlTypes;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOutboundMonitor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
    ];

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
        return hash('sha256', json_encode([$plan->id, $plan->assignments, $plan->tasks, $plan->telegram_text], JSON_THROW_ON_ERROR));
    }

    public static function formatTelegram(string $date, array $assignments): string
    {
        $lines = [CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('d.m.y · l'), ''];
        foreach ($assignments as $row) {
            $districtLabels = array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts'] ?? []);
            $lines[] = $row['name'].' — '.self::assignmentTitle($row).($districtLabels ? ' · '.(count($districtLabels) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' + ', $districtLabels)) : '');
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
            'date' => ['required', 'date_format:Y-m-d', 'in:'.now('Europe/Rome')->addDay()->toDateString()],
            'assignments' => ['present', 'array', 'max:50'],
            'assignments.*.user_id' => ['required', 'integer', 'distinct'],
            'assignments.*.activities' => ['present', 'array', 'max:6'],
            'assignments.*.activities.*' => ['string', 'in:'.implode(',', array_keys(self::ACTIVITIES))],
            'assignments.*.districts' => ['array', 'max:5'],
            'assignments.*.districts.*' => ['in:'.implode(',', array_keys(ScheduledControlTypes::DISTRICTS))],
            'assignments.*.note' => ['nullable', 'string', 'max:300'],
        ], ['date.in' => 'График доступен только на завтра. Обновите страницу.'])->validate();

        $scope = DailyTaskSettings::subjectIds(DailyTaskSettings::PLAN);
        $people = DailyTaskSettings::subjects(DailyTaskSettings::PLAN, ['admin', 'supervisor'])->get()->keyBy('id');
        if ($people->isEmpty() && ($scope === null || empty($work))) {
            throw ValidationException::withMessages(['assignments' => 'Нет сотрудников или поручений для публикации.']);
        }
        $statuses = $this->calendarStatuses($people, $date);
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
                'duty' => $legacyDuty, 'activities' => $activities, 'calendar_status' => $status,
                'districts' => $selected, 'note' => $status === 'work' ? trim($row['note'] ?? '') : '',
            ];
        }

        $workService = app(ShiftPlanWork::class);
        $normalized = $work === null ? null : $workService->normalize($actor, $date, $work);
        $telegramText = self::formatTelegram($date, $rows);

        $plan = Model::withoutEvents(fn () => DB::transaction(function () use ($actor, $date, $rows, $districts, $telegramText, $revision, $workService, $normalized, $scope): ShiftPlan {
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
            $workLines = ShiftPlanWork::telegramLines(array_values(array_filter($tasks, fn ($row) => is_array($row) && ($row['source'] ?? null) === 'shift-work-v2')));
            $plan->update([
                'assignments' => array_values($rows),
                'tasks' => $tasks,
                'telegram_text' => $telegramText.($workLines ? "\n\nПоручения\n".implode("\n", $workLines) : ''),
            ]);

            return $plan;
        }));

        DB::afterCommit(function () use ($plan, $revision): void {
            try {
                $this->notifyTelegram($plan, $plan->telegram_text, $revision !== null);
            } catch (\Throwable $exception) {
                report($exception);
                Log::warning('Shift plan saved, but Telegram delivery is not confirmed.', ['plan_id' => $plan->id]);
            }
        });

        return $plan;
    }

    private function notifyTelegram(ShiftPlan $plan, string $text, bool $updated): void
    {
        $chat = (string) config('services.telegram.shift_plan_chat_id');
        $thread = (string) config('services.telegram.shift_plan_thread_id');
        if (! filled(config('services.telegram.bot_token')) || $chat === '' || ! ctype_digit($thread) || (int) $thread < 1) {
            return;
        }

        $context = [
            'operation_key' => 'shift_plan:'.$plan->id.':'.substr(hash('sha256', $chat.'|'.$thread.'|'.$text), 0, 32),
            'notification_type' => 'shift_plan',
            'method' => 'sendMessage',
            'bot' => 'work',
            'source_type' => 'ShiftPlan',
            'source_id' => $plan->id,
            'chat_id' => $chat,
            'message_thread_id' => $thread,
        ];
        $monitor = app(TelegramOutboundMonitor::class);
        if (! Schema::hasTable('telegram_outbound_operations') || ! $monitor->reserveExpected($context)) {
            return;
        }

        $message = '<b>'.($updated ? 'График дежурств обновлён' : 'График дежурств').'</b>'."\n\n".e($text);
        if (mb_strlen(strip_tags($message)) > 4096) {
            $message = '<b>'.($updated ? 'График дежурств обновлён' : 'График дежурств').'</b>'."\n\n"
                .e(mb_substr($text, 0, 3800))."…\n".'<a href="'.e(route('page-shift-plan')).'">Открыть график</a>';
        }
        $receipt = $monitor->withContext($context, fn () => app(TelegramBotService::class)
            ->sendMessage($chat, $message, $thread));
        if (! $receipt) {
            Log::warning('Shift plan Telegram delivery is not confirmed.', ['plan_id' => $plan->id]);
        }
    }
}
