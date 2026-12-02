<?php

namespace App\Services;

use App\Models\ShiftDuty;
use App\Models\ShiftPlan;
use App\Models\Task;
use App\Models\TaskRoom;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\Telegram\ScheduledControlTypes;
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

    public function publish(User $actor, string $date, array $assignments, array $tasks): ShiftPlan
    {
        abort_unless($actor->isApproved() && $actor->role === 'admin', 403);
        app(RolePreviewContext::class)->assertWritable();
        $data = Validator::make(compact('date', 'assignments', 'tasks'), [
            'date' => ['required', 'date_format:Y-m-d', 'in:'.now('Europe/Rome')->addDay()->toDateString()],
            'assignments' => ['required', 'array', 'min:1', 'max:50'],
            'assignments.*.user_id' => ['required', 'integer', 'distinct'],
            'assignments.*.activities' => ['present', 'array', 'max:6'],
            'assignments.*.activities.*' => ['string', 'in:'.implode(',', array_keys(self::ACTIVITIES))],
            'assignments.*.districts' => ['array', 'max:5'],
            'assignments.*.districts.*' => ['in:'.implode(',', array_keys(ScheduledControlTypes::DISTRICTS))],
            'assignments.*.note' => ['nullable', 'string', 'max:300'],
            'tasks' => ['array', 'max:40'],
            'tasks.*.title' => ['required', 'string', 'max:200'],
            'tasks.*.time' => ['nullable', 'date_format:H:i'],
            'tasks.*.assignees' => ['required', 'array', 'min:1', 'max:50'],
            'tasks.*.assignees.*' => ['integer'],
        ], ['date.in' => 'Планирование доступно только на завтра. Обновите страницу.'])->validate();

        $people = User::query()->activeStaff()->whereIn('role', ['admin', 'supervisor'])->get()->keyBy('id');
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

        $planned = [];
        foreach ($data['tasks'] as $row) {
            $ids = array_values(array_unique(array_map('intval', $row['assignees'])));
            foreach ($ids as $id) {
                if (! isset($rows[$id]) || $rows[$id]['calendar_status'] !== 'work') {
                    throw ValidationException::withMessages(['tasks' => 'Назначайте поручения только работающим сотрудникам из плана.']);
                }
            }
            $title = trim($row['title']);
            if ($title === '') {
                throw ValidationException::withMessages(['tasks' => 'Введите название поручения.']);
            }
            $planned[] = ['title' => $title, 'time' => ($row['time'] ?? null) ?: null, 'assignees' => $ids];
        }
        $lines = [CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('d.m.y · l'), ''];
        foreach ($rows as $row) {
            $districtLabels = array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key], $row['districts']);
            $lines[] = $row['name'].' — '.self::assignmentTitle($row).($districtLabels ? ' · '.(count($districtLabels) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' + ', $districtLabels)) : '');
            if ($row['note'] !== '') {
                $lines[] = $row['note'];
            }
        }
        if ($planned !== []) {
            $lines[] = '';
            $lines[] = 'План работы';
            foreach ($planned as $task) {
                $lines[] = ($task['time'] ? $task['time'].' · ' : '').$task['title'].' — '.implode(', ', array_map(fn ($id) => $rows[$id]['name'], $task['assignees']));
            }
        }

        return Model::withoutEvents(fn () => DB::transaction(function () use ($actor, $date, $rows, $districts, $planned, $lines): ShiftPlan {
            if (ShiftPlan::query()->whereDate('date', $date)->exists()) {
                throw ValidationException::withMessages(['date' => 'На эту дату уже опубликован план.']);
            }
            // Do not silently overwrite the existing OKS assignment.
            $existing = ShiftDuty::query()->whereDate('date', $date)->lockForUpdate()->get();
            foreach ($existing as $duty) {
                if (! isset($districts[$duty->district_key]) || $districts[$duty->district_key] !== (int) $duty->user_id) {
                    throw ValidationException::withMessages(['assignments' => 'Назначения отличаются от сохранённых назначений ОКС. Согласуйте их перед публикацией.']);
                }
            }
            $plan = ShiftPlan::create([
                'date' => $date, 'published_by' => $actor->id, 'assignments' => array_values($rows),
                'tasks' => [], 'telegram_text' => implode("\n", $lines), 'published_at' => now(),
            ]);
            foreach ($districts as $district => $id) {
                ShiftDuty::query()->firstOrCreate(['date' => $date, 'district_key' => $district], ['user_id' => $id]);
            }
            if ($planned !== []) {
                $room = TaskRoom::create([
                    'title' => 'План смены · '.$date, 'description' => 'shift-plan-v1',
                    'created_by' => $actor->id, 'status' => 'active',
                ]);
                $board = $room->boards()->create([
                    'title' => 'Поручения смены', 'created_by' => $actor->id, 'status' => 'active', 'sort_order' => 0,
                ]);
                $board->createDefaultColumns();
                $column = $board->columns()->where('slug', 'new')->firstOrFail();
                foreach ($planned as $i => &$row) {
                    $task = Task::create([
                        'task_room_id' => $room->id, 'task_board_id' => $board->id, 'task_board_column_id' => $column->id,
                        'created_by' => $actor->id, 'assigned_to' => $row['assignees'][0],
                        'title' => $row['title'], 'status' => 'new', 'priority' => 'normal', 'sort_order' => $i,
                        'starts_at' => CarbonImmutable::parse($date.' '.($row['time'] ?? '00:00'), 'Europe/Rome')->setTimezone(config('app.timezone')),
                    ]);
                    $task->assignees()->sync($row['assignees']);
                    $room->users()->syncWithoutDetaching(array_fill_keys($row['assignees'], ['role' => 'member']));
                    $row['task_id'] = $task->id;
                }
                unset($row);
                $plan->update(['tasks' => $planned]);
            }
            return $plan;
        }));
    }
}
