<?php

namespace App\Services\Tasks;

use App\Models\ShiftPlan;
use App\Models\Task;
use App\Models\User;
use App\Services\Apartments\ApartmentAccessService;
use App\Services\ShiftPlanService;
use App\Services\Telegram\DailyFormTelegram;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ShiftPlanWork
{
    private const SOURCE = 'shift-work-v2';

    public const ACTIVITY_SOURCE = 'shift-activity-v1';

    public static function rows(?ShiftPlan $plan, string $source = self::SOURCE): array
    {
        return array_values(array_filter($plan?->tasks ?? [], fn ($row) => is_array($row) && ($row['source'] ?? null) === $source));
    }

    /** Only actual duties are actionable. Work schedule, home, office and absences are statuses. */
    public static function activityRows(array $assignments): array
    {
        $rows = [];
        foreach ($assignments as $assignment) {
            $id = (int) $assignment['user_id'];
            $zones = array_map(fn ($key) => \App\Services\Telegram\ScheduledControlTypes::DISTRICTS[$key] ?? $key, $assignment['districts'] ?? []);
            foreach (array_unique(ShiftPlanService::activitiesFor($assignment)) as $activity) {
                if (! in_array($activity, ['duty', 'control', 'coaching', 'admin', 'training'], true)) {
                    continue;
                }
                $label = ShiftPlanService::ACTIVITIES[$activity];
                $subtitle = in_array($activity, ['duty', 'admin'], true) && $zones !== [] ? implode(' + ', $zones) : 'На весь день';
                $rows[] = [
                    'source' => self::ACTIVITY_SOURCE,
                    'key' => 'activity:'.$id.':'.$activity,
                    'activity' => $activity,
                    'label' => $label,
                    'subtitle' => $subtitle,
                    'type' => 'general',
                    'assignees' => [$id],
                    'apartment_id' => null,
                    'subject_employee_id' => null,
                    'start' => '00:00',
                    'end' => null,
                    'title' => $label.($subtitle !== 'На весь день' ? ' · '.$subtitle : ''),
                    'note' => trim((string) ($assignment['note'] ?? '')),
                ];
            }
        }

        return $rows;
    }

    public function normalize(User $actor, string $date, array $work): array
    {
        $data = Validator::make(['work' => $work], [
            'work' => ['array', 'max:100'],
            'work.*.key' => ['required', 'uuid', 'distinct'],
            'work.*.type' => ['required', 'in:'.implode(',', array_keys(Task::TYPES))],
            'work.*.assignees' => ['required', 'array', 'min:1', 'max:10'],
            'work.*.assignees.*' => ['integer', 'min:1'],
            'work.*.apartment_id' => ['nullable', 'integer', 'min:1'],
            'work.*.subject_employee_id' => ['nullable', 'integer', 'min:1'],
            'work.*.start' => ['required', 'date_format:H:i'],
            'work.*.end' => ['nullable', 'date_format:H:i'],
            'work.*.title' => ['nullable', 'string', 'max:255'],
            'work.*.note' => ['nullable', 'string', 'max:1000'],
        ])->validate()['work'];
        if ($data === []) return [];

        $people = DailyTaskSettings::subjects(DailyTaskSettings::PLAN)->get()->keyBy('id');
        $statuses = app(ShiftPlanService::class)->calendarStatuses($people, $date);
        $apartments = app(ApartmentAccessService::class)->visibleQuery($actor)->where('is_active', true)->get()->keyBy('id');
        $result = [];
        foreach ($data as $index => $row) {
            $fail = static function (string $message) use ($index): never {
                throw ValidationException::withMessages(['work.'.$index => 'Поручение '.($index + 1).': '.$message]);
            };
            $ids = array_values(array_unique(array_map('intval', $row['assignees'])));
            sort($ids);
            $type = $row['type'];
            $apartmentId = filled($row['apartment_id'] ?? null) ? (int) $row['apartment_id'] : null;
            $subjectId = filled($row['subject_employee_id'] ?? null) ? (int) $row['subject_employee_id'] : null;
            foreach ($ids as $id) {
                if (! $people->has($id) || ($statuses[$id] ?? null) !== 'work') $fail('Исполнитель не работает по подтверждённому графику.');
                if (in_array($type, ['control', 'coaching'], true) && ! $people[$id]->canViewAllStaffActivity()) $fail('Исполнитель не может проводить эту проверку.');
            }
            if (in_array($type, ['cleaning', 'control', 'antigoccia'], true) && ! $apartmentId) $fail('Выберите квартиру.');
            if ($apartmentId && ! $apartments->has($apartmentId)) $fail('Квартира недоступна.');
            if (in_array($type, ['control', 'coaching'], true)) {
                if (! $subjectId || ! $people->has($subjectId) || ! in_array($people[$subjectId]->role, $type === 'coaching' ? ['cleaner'] : ['cleaner', 'supervisor'], true) || in_array($subjectId, $ids, true)) $fail('Выберите проверяемого сотрудника, отличного от исполнителей.');
            } else {
                $subjectId = null;
            }
            $end = filled($row['end'] ?? null) ? $row['end'] : null;
            if ($end !== null && $end <= $row['start']) $fail('Срок должен быть позже начала.');
            $title = trim((string) ($row['title'] ?? ''));
            if ($type === 'general' && $title === '') $fail('Введите название задачи.');
            if ($title === '') $title = Task::TYPES[$type].($apartmentId ? ' · '.$apartments[$apartmentId]->name : '');
            $result[] = [
                'source' => self::SOURCE, 'key' => $row['key'], 'type' => $type,
                'assignees' => $ids, 'apartment_id' => $apartmentId, 'subject_employee_id' => $subjectId,
                'start' => $row['start'], 'end' => $end, 'title' => mb_substr($title, 0, 255),
                'note' => trim((string) ($row['note'] ?? '')),
            ];
        }
        return $result;
    }

    /** Called inside the same locked transaction as plan publication. Never touch unrelated tasks. */
    public function sync(ShiftPlan $plan, User $actor, string $date, array $rows, string $source = self::SOURCE): array
    {
        $old = collect(self::rows($plan, $source))->keyBy('key');
        $legacy = array_values(array_filter($plan->tasks ?? [], fn ($row) => ! is_array($row) || ($row['source'] ?? null) !== $source));
        $incoming = collect($rows)->keyBy('key');
        $service = app(DefaultTaskBoardService::class);
        $board = null;
        $column = null;
        foreach ($old as $key => $previous) {
            $next = $incoming->get($key);
            $previousData = $previous;
            unset($previousData['task_id']);
            if ($next == $previousData) continue;
            $task = Task::query()->whereKey($previous['task_id'])->lockForUpdate()->first();
            if (! $task || $task->is_academy_onboarding || $task->status !== 'new'
                || DB::table('focus_task_completions')->where('task_id', $task->id)->exists()) {
                throw ValidationException::withMessages(['work' => 'Нельзя изменить или удалить начатое либо выполненное поручение: '.($previous['title'] ?? '')]);
            }
            if (! $next) {
                $task->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            }
        }
        foreach ($rows as $row) {
            $previous = $old->get($row['key']);
            $previousData = $previous ?? [];
            unset($previousData['task_id']);
            if ($row == $previousData) {
                $legacy[] = $previous;
                continue;
            }
            if ($previous) {
                $task = Task::query()->whereKey($previous['task_id'])->lockForUpdate()->firstOrFail();
            } else {
                $board ??= $service->board();
                $column ??= $service->defaultColumn();
                $task = new Task([
                    'task_room_id' => $board->task_room_id, 'task_board_id' => $board->id,
                    'task_board_column_id' => $column->id, 'created_by' => $actor->id,
                    'status' => 'new', 'priority' => 'normal', 'sort_order' => 0,
                ]);
            }
            $start = CarbonImmutable::parse($date.' '.$row['start'], 'Europe/Rome');
            $deadline = $row['end'] ? CarbonImmutable::parse($date.' '.$row['end'], 'Europe/Rome') : null;
            $task->fill([
                'type' => $row['type'], 'title' => $row['title'], 'description' => $row['note'] ?: null,
                'apartment_id' => $row['apartment_id'], 'subject_employee_id' => $row['subject_employee_id'],
                'assigned_to' => $row['assignees'][0], 'starts_at' => $start, 'deadline_at' => $deadline,
            ])->save();
            $task->assignees()->sync($row['assignees']);
            $legacy[] = $row + ['task_id' => $task->id];
        }
        return $legacy;
    }

    public static function telegramLines(array $rows): array
    {
        $lines = [];
        $people = User::query()->whereIn('id', collect($rows)->pluck('assignees')->flatten()->merge(collect($rows)->pluck('subject_employee_id'))->filter()->unique())->get(['id', 'name', 'telegram_username'])->mapWithKeys(fn (User $user) => [$user->id => DailyFormTelegram::person($user->name, $user->telegram_username)]);
        foreach ($rows as $row) {
            $names = collect($row['assignees'])->map(fn ($id) => $people[$id] ?? 'Сотрудник')->implode(' + ');
            $lines[] = $row['start'].($row['end'] ? '–'.$row['end'] : '').' · '.$row['title'].' — '.$names
                .($row['subject_employee_id'] ? ' · '.$people->get($row['subject_employee_id'], 'Сотрудник') : '');
            if (filled($row['note'])) $lines[] = $row['note'];
        }
        return $lines;
    }
}
