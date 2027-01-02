<?php

use App\Models\Task;
use App\Services\Apartments\ApartmentAccessService;
use App\Models\TaskBoard;
use App\Models\TaskBoardColumn;
use App\Models\User;
use App\Services\Tasks\DefaultTaskBoardService;
use App\Services\Tasks\TaskTelegramNotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public ?int $boardFilterId = null;

    public bool $mineOnly = false;

    public ?int $assigneeFilterId = null;

    public function updatedMineOnly(): void
    {
        $this->assigneeFilterId = null;
        $this->resetPage();
    }

    public function updatedAssigneeFilterId(): void
    {
        $this->resetPage();
    }

    public function getAssigneeFilterOptionsProperty()
    {
        if (! $this->canCreateTasks) {
            return collect();
        }

        return User::query()->activeStaff()->orderBy('name')->orderBy('id')->get(['id', 'name']);
    }

    public function updatedBoardFilterId(): void
    {
        $this->resetPage();
    }

    public bool $createTaskOpen = false;

    public ?int $boardId = null;
    public ?int $columnId = null;

    public array $assigneeIds = [];

    public ?string $title = '';
    public array $subtasks = [];
    public ?string $description = '';
    public string $type = 'general';
    public ?int $apartmentId = null;
    public ?int $subjectEmployeeId = null;
    public string $priority = 'normal';
    public string $category = '';
    public string $reminderPolicy = 'auto';
    public ?string $reminderAt = null;
    public ?string $deadlineAt = '';
    public string $deadlineDate = '';
    public string $deadlineTime = '';
    public ?string $plannedStart = null;
    public ?int $durationMinutes = null;
    public string $repeatRule = 'none';
    public array $repeatWeekdays = [];

    public function mount(DefaultTaskBoardService $defaultBoard): void
    {
        $this->mineOnly = request()->boolean('mine');
        if (request()->boolean('create') && $this->canCreateTasks) {
            $this->openCreateTask($defaultBoard);
        }
    }

    public function getCanCreateTasksProperty(): bool
    {
        return $this->isTaskAdmin(Auth::user());
    }

public function updatedDeadlineDate(): void
{
    if (blank($this->deadlineDate)) {
        $this->deadlineTime = '';
        $this->dispatch('task-deadline-cleared');
    }
}

public function setDeadlineToday(): void
{
    $this->deadlineDate = now('Europe/Rome')->toDateString();
}

public function setDeadlineTomorrow(): void
{
    $this->deadlineDate = now('Europe/Rome')->addDay()->toDateString();
}

public function clearDeadline(): void
{
    $this->deadlineAt = '';
    $this->deadlineDate = '';
    $this->deadlineTime = '';
    $this->dispatch('task-deadline-cleared');
}

public function taskBadge(Task $task): string
{
    if (! $task->deadline_at) {
        return 'Без срока';
    }

    if ($task->deadline_at->isPast()) {
        return '🔥 Горит';
    }

    if ($task->deadline_at->isToday()) {
        return 'Сегодня';
    }

    if ($task->deadline_at->isTomorrow()) {
        return 'Завтра';
    }

    return $task->deadline_at->format('d.m');
}

    public function getGreetingTitleProperty(): string
    {
        $name = Auth::user()?->name;

        if (! $name) {
            return 'Привет!';
        }

        $firstName = explode(' ', trim($name))[0];

        return 'Привет, ' . $firstName . '!';
    }

    public function getGreetingTextProperty(): string
    {
        $todayCount = $this->todayTasksCount();
        $todayClosingCount = $this->todayClosingTasksCount();
        $todayStartedCount = $this->todayStartedTasksCount();
        $todayInProgressCount = $this->todayInProgressTasksCount();

        $overdueCount = $this->overdueTasksCount();
        $tomorrowCount = $this->tomorrowTasksCount();

        if ($overdueCount > 0) {
            return 'Горит ' . $overdueCount . ' ' . $this->taskWord($overdueCount) . '. Сначала лучше закрыть их.';
        }

        if ($todayCount > 0) {
            if ($todayClosingCount > 0 && $todayClosingCount === $todayCount) {
                return 'Сегодня нужно закрыть ' . $todayCount . ' ' . $this->taskWordAccusative($todayCount);
            }

            if ($todayStartedCount > 0 && $todayStartedCount === $todayCount) {
                return 'Сегодня начинается ' . $todayCount . ' ' . $this->taskWord($todayCount);
            }

            if ($todayInProgressCount > 0) {
                return 'Сегодня в работе ' . $todayCount . ' ' . $this->taskWord($todayCount);
            }

            return 'У тебя сегодня ' . $todayCount . ' ' . $this->taskWord($todayCount);
        }

        if ($tomorrowCount > 0) {
            return 'Сегодня задач нет, но завтра ' . $tomorrowCount . ' ' . $this->taskWord($tomorrowCount);
        }

        $nextTask = $this->nextTask();

        if ($nextTask?->deadline_at) {
            return 'Сегодня задач нет. Ближайшая — ' . $nextTask->deadline_at->translatedFormat('d F');
        }

        return 'Сегодня задач нет';
    }

    public function getBoardsProperty()
    {
        $user = Auth::user();

        return TaskBoard::query()
            ->with(['room'])
            ->withCount([
                'tasks as active_tasks_count' => fn ($query) => $query
                    ->whereNotIn('status', ['done', 'cancelled']),
            ])
            ->where('status', 'active')
            ->whereHas('room', function ($query) use ($user) {
                if ($this->isTaskAdmin($user)) {
                    return;
                }

                $query->whereHas('users', fn ($q) => $q->where('users.id', $user->id));
            })
            ->orderByRaw("title = 'Разовые поручения' desc")
            ->orderByDesc('updated_at')
            ->get();
    }

    public function getTasksProperty()
    {
        return $this->baseActiveTasksQuery()
            ->with(['room', 'board', 'column', 'assignees', 'assignee', 'checklistItems'])
            ->withCount([
                'comments',
                'checklistItems',
                'checklistItems as done_checklist_items_count' => fn ($query) => $query
                    ->where('is_done', true),
            ])
            ->when($this->boardFilterId, function ($query) {
                $query->where('task_board_id', $this->boardFilterId);
            })
            ->orderByRaw("
                CASE
                    WHEN deadline_at IS NOT NULL AND deadline_at < ? THEN 0
                    WHEN deadline_at IS NOT NULL AND DATE(deadline_at) = ? THEN 1
                    WHEN deadline_at IS NOT NULL THEN 2
                    ELSE 3
                END
            ", [
                now(),
                today()->toDateString(),
            ])
            ->orderBy('deadline_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(12);
    }

    public function getCreateBoardsProperty()
    {
        return TaskBoard::query()
            ->with(['room'])
            ->where('status', 'active')
            ->orderByRaw("title = 'Разовые поручения' desc")
            ->orderByDesc('updated_at')
            ->get();
    }

    public function getSelectedBoardProperty(): ?TaskBoard
    {
        if (! $this->boardId) {
            return null;
        }

        return TaskBoard::query()
            ->with(['room.users'])
            ->find($this->boardId);
    }

    public function getColumnsProperty()
    {
        if (! $this->boardId) {
            return collect();
        }

        return TaskBoardColumn::query()
            ->where('task_board_id', $this->boardId)
            ->orderBy('sort_order')
            ->get();
    }

public function getMembersProperty()
{
    if (! $this->selectedBoard || $this->selectedBoard->title === 'Разовые поручения') {
        return User::query()
            ->orderBy('name')
            ->get();
    }

    return $this->selectedBoard
        ->room
        ?->users()
        ->orderBy('name')
        ->get() ?? collect();
}

    public function updatedBoardId(): void
    {
        $this->columnId = $this->columns->first()?->id;
        $this->assigneeIds = [];
    }

    public function openCreateTask(DefaultTaskBoardService $defaultBoard): void
    {
        abort_unless($this->canCreateTasks, 403);

        if (! $this->boardId) {
            $board = $defaultBoard->board();
            $column = $defaultBoard->defaultColumn();

            $this->boardId = $board->id;
            $this->columnId = $column->id;
        }

        $this->assigneeIds = [Auth::id()];
        if (request()->boolean('planner')) {
            $plannerDate = request()->validate([
                'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            ]);

            $this->deadlineDate = $plannerDate['date'] ?? CarbonImmutable::now('Europe/Rome')->toDateString();
            $this->deadlineTime = '';
            $this->assigneeIds = [Auth::id()];
        }

        $this->createTaskOpen = true;
    }

    public function selectTaskAssignees(array $ids): void
    {
        abort_unless($this->canCreateTasks && $this->createTaskOpen, 403);
        $validated = validator(['ids' => $ids], ['ids' => ['present', 'array'], 'ids.*' => ['required', 'integer', 'distinct']])->validate();
        $selected = array_map('intval', $validated['ids']);
        $allowed = $this->members->pluck('id')->map(fn ($id) => (int) $id)->all();
        abort_unless(array_diff($selected, $allowed) === [], 422);
        $this->assigneeIds = array_values($selected);
        $this->resetValidation('assigneeIds');
    }

    public function selectTaskSubject(int|string|null $id): void
    {
        abort_unless($this->canCreateTasks && $this->createTaskOpen && in_array($this->type, ['control', 'coaching'], true), 403);
        if ($id === '' || $id === null) {
            $this->subjectEmployeeId = null;
        } else {
            abort_unless(User::query()->activeStaff()->whereIn('role', $this->type === 'coaching' ? ['cleaner'] : ['cleaner', 'supervisor'])->whereKey($id)->exists(), 422);
            $this->subjectEmployeeId = (int) $id;
        }
        $this->resetValidation('subjectEmployeeId');
    }

    public function updatedType(): void
    {
        $this->subjectEmployeeId = null;
        $this->apartmentId = null;
        if ($this->type !== 'general') {
            $this->repeatRule = 'none';
            $this->repeatWeekdays = [];
        }
    }

    public function addSubtask(): void
    {
        abort_unless($this->canCreateTasks && $this->createTaskOpen, 403);
        if (count($this->subtasks) < 30) {
            $this->subtasks[] = ['key' => (string) \Illuminate\Support\Str::uuid(), 'title' => '', 'deadline_at' => null];
        }
    }

    public function removeSubtask(int $index): void
    {
        abort_unless($this->canCreateTasks && $this->createTaskOpen, 403);
        unset($this->subtasks[$index]);
        $this->subtasks = array_values($this->subtasks);
        $this->resetValidation();
    }

    public function getCategorySuggestionsProperty()
    {
        return Task::query()->where('created_by', Auth::id())
            ->whereNotNull('category')->distinct()->orderBy('category')->limit(50)->pluck('category');
    }

    public function selectTaskApartment(int|string|null $id): void
    {
        abort_unless($this->canCreateTasks && $this->createTaskOpen, 403);
        if ($id === '' || $id === null) {
            $this->apartmentId = null;
        } else {
            abort_unless(app(ApartmentAccessService::class)->visibleQuery(Auth::user())->where('is_active', true)->whereKey($id)->exists(), 422);
            $this->apartmentId = (int) $id;
        }
        $this->resetValidation('apartmentId');
    }

    public function removeTaskAssignee(int $userId): void
    {
        abort_unless($this->canCreateTasks, 403);
        $this->assigneeIds = array_values(array_filter($this->assigneeIds, fn ($id) => (int) $id !== $userId));
    }

    public function closeCreateTask(): void
    {
        $this->createTaskOpen = false;

        $this->title = '';
        $this->description = '';
        $this->subtasks = [];
        $this->deadlineAt = '';
        $this->deadlineDate = '';
        $this->deadlineTime = '';
        $this->plannedStart = null;
        $this->durationMinutes = null;
        $this->repeatRule = 'none';
        $this->repeatWeekdays = [];
        $this->priority = 'normal';
        $this->category = '';
        $this->reminderPolicy = 'auto';
        $this->reminderAt = null;
        $this->type = 'general';
        $this->apartmentId = null;
        $this->subjectEmployeeId = null;
        $this->assigneeIds = [];

        $this->resetValidation();
    }

    public function createTask(
        TaskTelegramNotificationService $telegram,
        DefaultTaskBoardService $defaultBoard,
    ): void {
        abort_unless($this->canCreateTasks, 403);

        $this->title = trim((string) $this->title);
        $this->category = trim($this->category);
        $this->subtasks = array_map(function ($subtask) {
            if (is_array($subtask) && is_string($subtask['title'] ?? null)) {
                $subtask['title'] = trim($subtask['title']);
            }
            return $subtask;
        }, $this->subtasks);
        $this->validate([
            'boardId' => ['nullable', 'exists:task_boards,id'],
            'columnId' => ['nullable', 'exists:task_board_columns,id'],
            'assigneeIds' => ['array'],
            'assigneeIds.*' => ['integer', 'distinct', 'exists:users,id'],
            'title' => ['required', 'string', 'max:255'],
            'subtasks' => ['array', 'list', 'max:30'],
            'subtasks.*' => ['array:key,title,deadline_at'],
            'subtasks.*.title' => ['required', 'string', 'max:255'],
            'subtasks.*.deadline_at' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', 'in:'.implode(',', array_keys(Task::TYPES))],
            'apartmentId' => ['nullable', 'integer', 'exists:apartments,id'],
            'subjectEmployeeId' => ['nullable', 'integer', 'exists:users,id'],
            'priority' => ['required', 'in:low,normal,high,urgent'],
            'subtasks.*.key' => ['nullable', 'string', 'max:36'],
            'category' => ['nullable', 'string', 'max:60'],
            'reminderPolicy' => ['required', 'in:auto,none,custom'],
            'reminderAt' => ['nullable', 'required_if:reminderPolicy,custom', 'date_format:Y-m-d\\TH:i'],
            'deadlineDate' => ['nullable', 'date_format:Y-m-d'],
            'deadlineTime' => ['nullable', 'date_format:H:i'],
            'plannedStart' => ['nullable', 'required_if:type,event', 'date_format:Y-m-d\\TH:i'],
            'durationMinutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'repeatRule' => ['required', 'in:none,daily,weekdays,weekly,custom'],
            'repeatWeekdays' => ['array', 'max:7'],
            'repeatWeekdays.*' => ['integer', 'between:1,7', 'distinct'],
        ], [
            'subtasks.*.title.required' => 'Заполни или удали пустую подзадачу.',
            'subtasks.*.title.max' => 'В подзадаче допустимо до 255 символов.',
            'title.required' => 'Напиши название задачи.',
            'title.max' => 'Название слишком длинное.',
            'description.max' => 'Описание слишком длинное.',
            'plannedStart.required_if' => 'Выбери время начала события.',
            'reminderAt.required_if' => 'Выбери дату и время напоминания.',
        ]);

        $allowedAssigneeIds = $this->members->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (array_diff(array_map('intval', $this->assigneeIds), $allowedAssigneeIds) !== []) {
            $this->addError('assigneeIds', 'Выбери доступных исполнителей.');
            return;
        }

        if ($this->reminderPolicy === 'custom' && $this->assigneeIds === []) {
            $this->addError('assigneeIds', 'Укажи исполнителя для напоминания.');
            return;
        }

        if ($this->reminderPolicy === 'custom' && CarbonImmutable::parse($this->reminderAt)->isPast()) {
            $this->addError('reminderAt', 'Выбери будущее время напоминания.');
            return;
        }

        if ($this->durationMinutes && blank($this->plannedStart)) {
            $this->addError('plannedStart', 'Укажи начало для длительности.');
            return;
        }

        if ($this->repeatRule !== 'none') {
            if ($this->type !== 'general' || $this->assigneeIds === []) {
                $this->addError('repeatRule', 'Повтор доступен для обычной задачи с исполнителем.');
                return;
            }
            if ($this->repeatRule === 'custom' && $this->repeatWeekdays === []) {
                $this->addError('repeatWeekdays', 'Выбери дни недели.');
                return;
            }
            if (blank($this->plannedStart) && blank($this->deadlineDate)) {
                $first = CarbonImmutable::now('Europe/Rome')->startOfDay();
                $candidate = $first;
                while (! \App\Services\Tasks\TaskRecurrenceService::matches($this->repeatRule, $this->repeatWeekdays, $first, $candidate)) {
                    $candidate = $candidate->addDay();
                }
                $this->deadlineDate = $candidate->toDateString();
            }
            $anchor = CarbonImmutable::parse($this->plannedStart ?: $this->deadlineDate, 'Europe/Rome')->startOfDay();
            if (! \App\Services\Tasks\TaskRecurrenceService::matches($this->repeatRule, $this->repeatWeekdays, $anchor, $anchor)) {
                $this->addError('repeatRule', 'Дата первой задачи должна соответствовать выбранным дням повтора.');
                return;
            }
        }

        if (filled($this->deadlineTime) && blank($this->deadlineDate)) {
            $this->addError('deadlineDate', 'Выбери дату для времени.');
            return;
        }
        $this->deadlineAt = blank($this->deadlineDate) ? null
            : $this->deadlineDate.' '.(filled($this->deadlineTime) ? $this->deadlineTime.':00' : '23:59:59');

        if (filled($this->plannedStart) && filled($this->deadlineAt)
            && CarbonImmutable::parse($this->plannedStart)->gt(CarbonImmutable::parse($this->deadlineAt))) {
            $this->addError('plannedStart', 'Начало задачи должно быть до срока выполнения.');
            return;
        }

        if (! in_array($this->type, ['cleaning', 'control', 'antigoccia', 'inventory'], true)) {
            $this->apartmentId = null;
        }

        if ($this->apartmentId !== null) {
            abort_unless(app(ApartmentAccessService::class)->visibleQuery(Auth::user())->where('is_active', true)->whereKey($this->apartmentId)->exists(), 403);
        }

        $subject = in_array($this->type, ['control', 'coaching'], true) ? $this->subjectEmployeeId : null;
        if ($subject !== null) {
            abort_unless(User::query()->activeStaff()->whereIn('role', $this->type === 'coaching' ? ['cleaner'] : ['cleaner', 'supervisor'])->whereKey($subject)->exists(), 422);
        }

        if ($this->boardId) {
            $board = TaskBoard::query()
                ->with(['room'])
                ->findOrFail($this->boardId);

            $column = $this->columnId
                ? TaskBoardColumn::query()
                    ->where('task_board_id', $board->id)
                    ->findOrFail($this->columnId)
                : $board->columns()->orderBy('sort_order')->first();
        } else {
            $board = $defaultBoard->board();
            $column = $defaultBoard->defaultColumn();
        }

        if (! $column) {
            $board->createDefaultColumns();

            $column = $board->columns()
                ->orderBy('sort_order')
                ->firstOrFail();
        }

        foreach ($this->assigneeIds as $userId) {
            $user = User::find($userId);

            if (! $user) {
                continue;
            }

            $board->room->users()->syncWithoutDetaching([
                $user->id => ['role' => 'member'],
            ]);
        }

        $task = DB::transaction(function () use ($board, $column, $subject) {
            $task = Task::create([
                'task_room_id' => $board->task_room_id,
                'task_board_id' => $board->id,
                'task_board_column_id' => $column->id,
                'created_by' => Auth::id(),
                'assigned_to' => $this->assigneeIds[0] ?? null,
                'title' => trim((string) $this->title),
                'description' => trim((string) $this->description) !== ''
                    ? trim((string) $this->description)
                    : null,
                'status' => $column->slug ?: 'new',
                'type' => $this->type,
                'apartment_id' => $this->apartmentId,
                'subject_employee_id' => $subject,
                'priority' => $this->priority,
                'category' => $this->category !== '' ? $this->category : null,
                'reminder_policy' => $this->reminderPolicy,
                'reminder_at' => $this->reminderPolicy === 'custom' ? $this->reminderAt : null,
                'starts_at' => $this->plannedStart ?: null,
                'duration_minutes' => $this->durationMinutes,
                'deadline_at' => $this->deadlineAt ?: null,
                'deadline_has_time' => blank($this->deadlineDate) || filled($this->deadlineTime),
                'sort_order' => Task::query()
                    ->where('task_board_column_id', $column->id)
                    ->max('sort_order') + 10,
            ]);

            $task->assignees()->sync($this->assigneeIds);

            foreach ($this->subtasks as $position => $subtask) {
                $task->checklistItems()->create([
                    'title' => trim((string) $subtask['title']),
                    'deadline_at' => filled($subtask['deadline_at'] ?? null) ? $subtask['deadline_at'] : null,
                    'sort_order' => ($position + 1) * 10,
                ]);
            }

            if ($this->repeatRule !== 'none') {
                app(\App\Services\Tasks\TaskRecurrenceService::class)->start(
                    $task, $this->repeatRule, $this->repeatWeekdays, CarbonImmutable::now('Europe/Rome')
                );
            }

            return $task;
        });

        $telegram->notifyTaskAssignees(
            $task->load(['assignees', 'assignee', 'room', 'board', 'column'])
        );

        $this->title = '';
        $this->description = '';
        $this->subtasks = [];
        $this->deadlineAt = '';
        $this->deadlineDate = '';
        $this->deadlineTime = '';
        $this->plannedStart = null;
        $this->durationMinutes = null;
        $this->repeatRule = 'none';
        $this->repeatWeekdays = [];
        $this->priority = 'normal';
        $this->category = '';
        $this->reminderPolicy = 'auto';
        $this->reminderAt = null;
        $this->type = 'general';
        $this->apartmentId = null;
        $this->subjectEmployeeId = null;
        $this->assigneeIds = [];
        $this->createTaskOpen = false;

        $this->redirectRoute('page-home', navigate: true);
    }

    protected function baseActiveTasksQuery()
    {
        $user = Auth::user();

        return Task::query()
            ->visibleFor($user)
            ->when($this->mineOnly, fn ($query) => $query->assignedTo($user))
            ->when(! $this->mineOnly && $this->assigneeFilterId && $this->isTaskAdmin($user),
                fn ($query) => $query->assignedTo($this->assigneeFilterId))
            ->notClosed();
    }

    protected function activeOnDateQuery($date)
    {
        $startOfDay = $date->copy()->startOfDay();
        $endOfDay = $date->copy()->endOfDay();

        return $this->baseActiveTasksQuery()
            ->where(function ($query) use ($startOfDay, $endOfDay) {
                $query
                    ->where(function ($query) use ($startOfDay, $endOfDay) {
                        $query
                            ->whereNotNull('starts_at')
                            ->whereNotNull('deadline_at')
                            ->where('starts_at', '<=', $endOfDay)
                            ->where('deadline_at', '>=', $startOfDay);
                    })
                    ->orWhere(function ($query) use ($startOfDay, $endOfDay) {
                        $query
                            ->whereNull('starts_at')
                            ->whereNotNull('deadline_at')
                            ->whereBetween('deadline_at', [$startOfDay, $endOfDay]);
                    })
                    ->orWhere(function ($query) use ($startOfDay, $endOfDay) {
                        $query
                            ->whereNotNull('starts_at')
                            ->whereNull('deadline_at')
                            ->whereBetween('starts_at', [$startOfDay, $endOfDay]);
                    });
            });
    }

    protected function todayTasksCount(): int
    {
        return $this->activeOnDateQuery(today())->count();
    }

    protected function tomorrowTasksCount(): int
    {
        return $this->activeOnDateQuery(today()->addDay())->count();
    }

    protected function overdueTasksCount(): int
    {
        return $this->baseActiveTasksQuery()
            ->whereNotNull('deadline_at')
            ->where('deadline_at', '<', now())
            ->count();
    }

    protected function todayClosingTasksCount(): int
    {
        return $this->baseActiveTasksQuery()
            ->whereDate('deadline_at', today())
            ->count();
    }

    protected function todayStartedTasksCount(): int
    {
        return $this->baseActiveTasksQuery()
            ->whereDate('starts_at', today())
            ->whereNotNull('deadline_at')
            ->whereDate('deadline_at', '>', today())
            ->count();
    }

    protected function todayInProgressTasksCount(): int
    {
        return $this->baseActiveTasksQuery()
            ->whereNotNull('starts_at')
            ->whereNotNull('deadline_at')
            ->whereDate('starts_at', '<', today())
            ->whereDate('deadline_at', '>', today())
            ->count();
    }

    protected function nextTask(): ?Task
    {
        return $this->baseActiveTasksQuery()
            ->whereNotNull('deadline_at')
            ->where('deadline_at', '>', now())
            ->orderBy('deadline_at')
            ->first();
    }

    protected function taskWord(int $count): string
    {
        $mod100 = $count % 100;

        if ($mod100 >= 11 && $mod100 <= 14) {
            return 'задач';
        }

        return match ($count % 10) {
            1 => 'задача',
            2, 3, 4 => 'задачи',
            default => 'задач',
        };
    }

    protected function taskWordAccusative(int $count): string
    {
        $mod100 = $count % 100;

        if ($mod100 >= 11 && $mod100 <= 14) {
            return 'задач';
        }

        return match ($count % 10) {
            1 => 'задачу',
            2, 3, 4 => 'задачи',
            default => 'задач',
        };
    }

    public function taskBackground(Task $task): string
    {
        if (! $task->deadline_at) {
            return '#F1F1F1';
        }

        if ($task->deadline_at->isPast()) {
            return '#F27B7B';
        }

        if ($task->deadline_at->isToday()) {
            return '#F7A6A6';
        }

        if ($task->deadline_at->isTomorrow()) {
            return '#F6CACA';
        }

        return '#F1F1F1';
    }

    public function taskTextColor(Task $task): string
    {
        return '#111111';
    }

    protected function isTaskAdmin($user): bool
    {
        if (! $user) {
            return false;
        }

        if (method_exists($user, 'canManageTasks')) {
            return $user->canManageTasks();
        }

        return isset($user->role) && in_array($user->role, ['admin', 'supervisor'], true);
    }
};
?>

<x-slot:header>
    @if($createTaskOpen && $this->canCreateTasks)
        <div class="hidden"></div>
    @else
    <div class="w-full h-[73px] flex items-center justify-between px-[15px]">
   <button
    type="button"
    onclick="history.back()"
    class="group flex h-[40px] min-w-[40px] items-center justify-center rounded-full cursor-pointer bg-[#E1E1E1] text-white backdrop-blur-md transition-all duration-500 ease-[cubic-bezier(0.22,1,0.36,1)] hover:bg-[#7D7D7D] hover:scale-[1.04] active:scale-[0.92]"
>
    <x-heroicon-o-arrow-left class="h-[20px] w-[20px] stroke-[2.4] transition-transform duration-500 ease-[cubic-bezier(0.22,1,0.36,1)] group-hover:scale-[1.08]" />
</button>

        <span class="text-[18px] leading-none flex items-center justify-center">
            Задачи
        </span>


     <button
            type="button"
     
            class="flex h-[40px] min-w-[40px] items-center justify-center rounded-full group cursor-pointer
                   bg-[#E1E1E1] backdrop-blur-md
                   text-white
                   transition-all duration-300
                   hover:bg-[#7D7D7D]"
        >
            <x-heroicon-o-magnifying-glass
                class="h-[20px] w-[20px] stroke-[2.4] group-active:scale-[0.95]"
            />
        </button>


    </div>
    @endif
</x-slot:header>

<div
    x-data
    x-on:open-create-task.window="$wire.call('openCreateTask')"
    @class(['tris-request-form min-h-full rounded-t-[40px] bg-white text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]' => $createTaskOpen && $this->canCreateTasks, 'flex h-full min-h-0 flex-col bg-white' => !$createTaskOpen || !$this->canCreateTasks])
>
    @if($createTaskOpen && $this->canCreateTasks)
    <div wire:key="task-create-page">
        @php
            $members = $this->members;
            $peopleOptions = $members->map(fn ($person) => ['id' => (int) $person->id, 'name' => (string) $person->name])->values()->all();
            $taskTypes = \App\Models\Task::TYPES;
            $weekdayLabels = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
            $repeatOptions = ['none' => 'Не повторять'] + \App\Services\Tasks\TaskRecurrenceService::RULES;
            $reminderOptions = ['auto' => 'По времени задачи', 'none' => 'Не напоминать', 'custom' => 'Выбрать время'];
            $priorityOptions = ['normal' => 'Обычная', 'high' => 'Важная'];
            $settings = [
                'deadline' => ['label' => 'Срок', 'summary' => 'deadlineLabel()'],
                'planning' => ['label' => $type === 'event' ? 'Когда' : 'Запланировать', 'summary' => 'planningLabel()'],
                'assignees' => ['label' => 'Исполнители', 'summary' => 'assigneeLabel()'],
                'category' => ['label' => 'Категория', 'summary' => '$wire.category || "Нет"'],
                'repeat' => ['label' => 'Повтор', 'summary' => 'repeatLabel()'],
                'reminder' => ['label' => 'Напоминание', 'summary' => 'reminderLabel()'],
                'priority' => ['label' => 'Приоритет', 'summary' => '$wire.priority === "high" || $wire.priority === "urgent" ? "Важная" : "Обычная"'],
            ];
            $settingIds = $type === 'event'
                ? ['planning', 'deadline', 'assignees', 'category', 'reminder', 'priority']
                : ['deadline', 'planning', 'assignees', 'category', 'repeat', 'reminder', 'priority'];
            if ($type !== 'general') {
                $settingIds = array_values(array_diff($settingIds, ['repeat']));
            }
            $subjectOptions = in_array($type, ['control', 'coaching'], true)
                ? \App\Models\User::query()->activeStaff()->whereIn('role', $type === 'coaching' ? ['cleaner'] : ['cleaner', 'supervisor'])->orderBy('name')->get(['id', 'name'])
                : collect();
            $apartmentOptions = in_array($type, ['cleaning', 'control', 'antigoccia', 'inventory'], true)
                ? app(\App\Services\Apartments\ApartmentAccessService::class)->visibleQuery(auth()->user())->where('is_active', true)->get()->map(fn ($apartment) => ['id' => (int) $apartment->id, 'name' => (string) $apartment->workLabel()])->sortBy('name')->values()
                : collect();
        @endphp

        <form wire:submit="createTask" class="mx-auto max-w-[640px] px-5 pb-24 pt-[max(28px,env(safe-area-inset-top))]"
            x-data="{
                settingsOpen: false,
                activeSetting: '',
                subtaskIndex: null,
                search: '',
                people: @js($peopleOptions),
                currentUser: @js((int) auth()->id()),
                today: @js(now('Europe/Rome')->toDateString()),
                tomorrow: @js(now('Europe/Rome')->addDay()->toDateString()),
                typeLabels: @js($taskTypes),
                weekdays: @js($weekdayLabels),
                repeatOptions: @js($repeatOptions),
                openSetting(key, index = null) {
                    this.activeSetting = key;
                    this.subtaskIndex = index;
                    this.search = '';
                    this.settingsOpen = true;
                },
                closeSetting() {
                    this.settingsOpen = false;
                },
                dateLabel(value) {
                    if (!value) return '';
                    const date = String(value).slice(0, 10);
                    if (date === this.today) return 'Сегодня';
                    if (date === this.tomorrow) return 'Завтра';
                    const parts = date.split('-');
                    return parts.length === 3 ? parts[2] + '.' + parts[1] + (parts[0] !== this.today.slice(0, 4) ? '.' + parts[0] : '') : date;
                },
                dateTimeLabel(value) {
                    if (!value) return '';
                    const time = String(value).slice(11, 16);
                    return this.dateLabel(value) + (time ? ' · ' + time : '');
                },
                deadlineLabel() {
                    return this.dateLabel(this.$wire.deadlineDate)
                        ? this.dateLabel(this.$wire.deadlineDate) + (this.$wire.deadlineTime ? ' · ' + this.$wire.deadlineTime : '')
                        : 'Без срока';
                },
                durationLabel(value) {
                    const minutes = Number(value);
                    if (!minutes) return '';
                    if (minutes < 60) return minutes + ' мин';
                    return Math.floor(minutes / 60) + ' ч' + (minutes % 60 ? ' ' + minutes % 60 + ' мин' : '');
                },
                planningLabel() {
                    const start = this.dateTimeLabel(this.$wire.plannedStart);
                    const duration = this.durationLabel(this.$wire.durationMinutes);
                    return [start, duration].filter(Boolean).join(' · ') || (this.$wire.type === 'event' ? 'Выбрать' : 'Нет');
                },
                repeatLabel() {
                    if (this.$wire.repeatRule === 'none') return 'Нет';
                    if (this.$wire.repeatRule !== 'custom') return this.repeatOptions[this.$wire.repeatRule] || 'Нет';
                    const selected = (this.$wire.repeatWeekdays || []).map(Number);
                    return Object.keys(this.weekdays).filter(day => selected.includes(Number(day))).map(day => this.weekdays[day]).join(', ') || 'Выбрать дни';
                },
                reminderLabel() {
                    if (this.$wire.reminderPolicy === 'none') return 'Нет';
                    if (this.$wire.reminderPolicy === 'custom') return this.dateTimeLabel(this.$wire.reminderAt) || 'Выбрать время';
                    return 'Авто';
                },
                assigneeLabel() {
                    const ids = (this.$wire.assigneeIds || []).map(Number);
                    const names = this.people.filter(person => ids.includes(person.id)).map(person => person.id === this.currentUser ? 'Я' : person.name);
                    if (!names.length) return 'Не выбран';
                    return names.length > 1 ? names[0] + ' +' + (names.length - 1) : names[0];
                },
                matches(name) {
                    return String(name ?? '').toLocaleLowerCase().includes(this.search.trim().toLocaleLowerCase());
                },
                hasAssignee(id) {
                    return (this.$wire.assigneeIds || []).map(Number).includes(Number(id));
                },
                toggleAssignee(id) {
                    const ids = (this.$wire.assigneeIds || []).map(Number);
                    this.$wire.assigneeIds = ids.includes(id) ? ids.filter(value => value !== id) : [...ids, id];
                },
            }"
        >
            @if($errors->any())
                <div role="alert" class="mb-3 space-y-1 rounded-2xl bg-[#FFF1F0] px-4 py-3 text-[13px] text-[#C53B32]">
                    @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                </div>
            @endif

            <section aria-label="Тип задачи" class="mb-6 flex items-center gap-1 rounded-2xl bg-[#F4F4F4] p-1 text-[13px] font-medium">
                <button type="button" wire:click="$set('type', 'general')" :aria-pressed="$wire.type === 'general'"
                    :class="$wire.type === 'general' ? 'bg-white text-[#2A1F1A] shadow-sm' : 'text-[#777]'"
                    class="min-h-10 flex-1 rounded-xl px-2 transition-colors">Задача</button>
                <button type="button" wire:click="$set('type', 'event')" :aria-pressed="$wire.type === 'event'"
                    :class="$wire.type === 'event' ? 'bg-white text-[#2A1F1A] shadow-sm' : 'text-[#777]'"
                    class="min-h-10 flex-1 rounded-xl px-2 transition-colors">Событие</button>
                <button type="button" @click="openSetting('type')" :aria-pressed="!['general','event'].includes($wire.type)"
                    :class="!['general','event'].includes($wire.type) ? 'bg-white text-[#2A1F1A] shadow-sm' : 'text-[#777]'"
                    class="flex min-h-10 min-w-0 flex-[1.25] items-center justify-center gap-1 rounded-xl px-2 transition-colors">
                    <span class="truncate" x-text="['general','event'].includes($wire.type) ? 'Рабочая' : typeLabels[$wire.type]"></span>
                    <x-heroicon-o-chevron-down class="size-3 shrink-0" />
                </button>
            </section>

            <section class="border-b border-[#ECECEC] pb-5" aria-label="Текст задачи">
                <label for="task-title" class="sr-only">Название задачи</label>
                <input id="task-title" type="text" wire:model="title" maxlength="255" placeholder="Что нужно сделать?"
                    class="block min-h-12 w-full border-0 bg-transparent p-0 text-[28px] font-semibold leading-[1.2] tracking-[-0.035em] text-[#2A1F1A] outline-none placeholder:font-normal placeholder:text-black/35 focus-visible:ring-0" />
                <label for="task-description" class="sr-only">Описание</label>
                <textarea id="task-description" wire:model="description" rows="2" maxlength="2000" placeholder="Добавить описание"
                    class="mt-2 block min-h-12 w-full resize-y border-0 bg-transparent p-0 text-[16px] leading-[1.45] text-[#2A1F1A]/75 outline-none placeholder:text-black/35 focus-visible:ring-0"></textarea>
            </section>

            <section aria-label="Настройки задачи" class="divide-y divide-[#F1F1F1] border-b border-[#ECECEC] py-1">
                @if(in_array($type, ['control','coaching'], true))
                    <button type="button" @click="openSetting('subject')" wire:key="subject-setting-{{ $type }}" class="flex min-h-[52px] w-full items-center gap-3 text-left">
                        <x-heroicon-o-user-group class="size-5 shrink-0 text-[#858585]" />
                        <span class="shrink-0 text-[16px] font-medium">Сотрудник</span>
                        <span class="ml-auto min-w-0 truncate text-right text-[14px] text-[#777]">{{ $subjectOptions->firstWhere('id', $subjectEmployeeId)?->name ?? 'Не выбран' }}</span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#B9B9B9]" />
                    </button>
                @endif
                @if(in_array($type, ['cleaning','control','antigoccia','inventory'], true))
                    <button type="button" @click="openSetting('apartment')" wire:key="apartment-setting-{{ $type }}" class="flex min-h-[52px] w-full items-center gap-3 text-left">
                        <x-heroicon-o-home-modern class="size-5 shrink-0 text-[#858585]" />
                        <span class="shrink-0 text-[16px] font-medium">Квартира</span>
                        <span class="ml-auto min-w-0 truncate text-right text-[14px] text-[#777]">{{ $apartmentOptions->firstWhere('id', $apartmentId)['name'] ?? 'Не выбрана' }}</span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#B9B9B9]" />
                    </button>
                @endif
                @foreach($settingIds as $settingId)
                    <button type="button" wire:key="task-setting-{{ $settingId }}" @click="openSetting('{{ $settingId }}')" class="flex min-h-[52px] w-full items-center gap-3 text-left">
                        @switch($settingId)
                            @case('deadline')
                                <x-heroicon-o-calendar-days class="size-5 shrink-0 text-[#858585]" />
                                @break
                            @case('planning')
                                <x-heroicon-o-clock class="size-5 shrink-0 text-[#858585]" />
                                @break
                            @case('assignees')
                                <x-heroicon-o-user class="size-5 shrink-0 text-[#858585]" />
                                @break
                            @case('category')
                                <x-heroicon-o-tag class="size-5 shrink-0 text-[#858585]" />
                                @break
                            @case('repeat')
                                <x-heroicon-o-arrow-path class="size-5 shrink-0 text-[#858585]" />
                                @break
                            @case('reminder')
                                <x-heroicon-o-bell class="size-5 shrink-0 text-[#858585]" />
                                @break
                            @case('priority')
                                <x-heroicon-o-flag class="size-5 shrink-0 text-[#858585]" />
                                @break
                        @endswitch
                        <span class="shrink-0 text-[16px] font-medium">{{ $settings[$settingId]['label'] }}</span>
                        <span class="ml-auto min-w-0 truncate text-right text-[14px] text-[#777]" x-text="{{ $settings[$settingId]['summary'] }}"></span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#B9B9B9]" />
                    </button>
                @endforeach
            </section>

            <section class="py-2" aria-label="Подзадачи">
                @foreach($subtasks as $index => $subtask)
                    <div wire:key="new-subtask-{{ $subtask['key'] ?? $index }}" class="border-b border-[#F1F1F1] py-2">
                        <div class="flex items-center gap-2">
                            <div class="size-[17px] shrink-0 rounded-[5px] border border-[#C7C7C7]" aria-hidden="true"></div>
                            <input type="text" wire:model="subtasks.{{ $index }}.title" maxlength="255" placeholder="Название подзадачи" aria-label="Название подзадачи" class="min-h-11 min-w-0 flex-1 border-0 bg-transparent p-0 text-[16px] outline-none">
                            <button type="button" wire:click="removeSubtask({{ $index }})" aria-label="Удалить подзадачу" class="flex size-11 shrink-0 items-center justify-center text-[#999]"><x-heroicon-o-x-mark class="size-5" /></button>
                        </div>
                        <button type="button" @click="openSetting('subtask', {{ $index }})" class="ml-6 flex min-h-9 items-center gap-1.5 text-[13px] text-[#777]">
                            <x-heroicon-o-calendar-days class="size-4" />
                            <span x-text="dateTimeLabel($wire.subtasks[{{ $index }}]?.deadline_at) || 'Добавить срок'"></span>
                        </button>
                    </div>
                @endforeach
                <button type="button" wire:click="addSubtask" @disabled(count($subtasks) >= 30) class="flex min-h-12 items-center gap-2 text-[15px] font-medium text-[#317ab4]">
                    <x-heroicon-o-plus class="size-5" />Добавить подзадачу
                </button>
            </section>

            <div wire:key="task-settings-sheet">
            <x-ui.bottom-sheet x-model="settingsOpen">
                <div role="dialog" aria-modal="true" aria-labelledby="task-setting-title" class="px-5 pb-[max(16px,env(safe-area-inset-bottom))] pt-3">
                    <div class="mb-4 flex min-h-9 items-center justify-between gap-3">
                        <h2 id="task-setting-title" class="text-[22px] font-semibold tracking-[-0.025em]"
                            x-text="({type:'Рабочая задача', deadline:'Срок', planning:'Когда', assignees:'Исполнители', category:'Категория', repeat:'Повтор', reminder:'Напоминание', priority:'Приоритет', subject:'Сотрудник', apartment:'Квартира', subtask:'Срок подзадачи'})[activeSetting] || ''"></h2>
                        <button type="button" @click="closeSetting()" aria-label="Закрыть" class="flex size-9 items-center justify-center rounded-full bg-[#F4F4F4] text-[#777]"><x-heroicon-o-x-mark class="size-5" /></button>
                    </div>
                    {{-- Keep sheet dragging on its handle; scrolling and native pickers belong to this region. --}}
                    <div class="max-h-[55dvh] overflow-y-auto overscroll-contain" @keydown.enter.prevent @touchstart.stop @touchmove.stop @touchend.stop @touchcancel.stop>
                        <div x-show="activeSetting === 'type'" x-cloak class="divide-y divide-[#F1F1F1]">
                            @foreach($taskTypes as $typeId => $label)
                                @continue(in_array($typeId, ['general', 'event'], true))
                                <button type="button" wire:click="$set('type', '{{ $typeId }}')" @click="closeSetting()" class="flex min-h-12 w-full items-center gap-3 py-2 text-left text-[16px]">
                                    <x-mobile.task-icon :type="$typeId" class="size-6 shrink-0" />
                                    <span class="flex-1">{{ $label }}</span>
                                    <span x-show="$wire.type === @js($typeId)" class="shrink-0"><x-heroicon-o-check class="size-5 text-[#317ab4]" /></span>
                                </button>
                            @endforeach
                        </div>

                        <div x-show="activeSetting === 'deadline'" x-cloak class="space-y-3">
                            <div class="flex flex-wrap gap-2">
                                <button type="button" wire:click="setDeadlineToday" :class="$wire.deadlineDate === today ? 'bg-[#E3EFF9] text-[#317ab4]' : 'bg-[#F4F4F4] text-[#333]'" class="min-h-11 rounded-full px-4 text-[14px] font-medium">Сегодня</button>
                                <button type="button" wire:click="setDeadlineTomorrow" :class="$wire.deadlineDate === tomorrow ? 'bg-[#E3EFF9] text-[#317ab4]' : 'bg-[#F4F4F4] text-[#333]'" class="min-h-11 rounded-full px-4 text-[14px] font-medium">Завтра</button>
                                <button type="button" wire:click="clearDeadline" :class="!$wire.deadlineDate ? 'bg-[#E3EFF9] text-[#317ab4]' : 'bg-[#F4F4F4] text-[#333]'" class="min-h-11 rounded-full px-4 text-[14px] font-medium">Без срока</button>
                            </div>
                            <label class="flex min-h-12 flex-wrap items-center justify-between gap-2 text-[15px]">
                                <span>Дата</span>
                                <input type="date" wire:model.live="deadlineDate" aria-label="Дата срока" class="min-w-0 max-w-full rounded-xl border-0 bg-[#F4F4F4] px-3 py-2 text-[16px]">
                            </label>
                            <div x-show="$wire.deadlineDate">
                                <label class="flex min-h-12 flex-wrap items-center justify-between gap-2 text-[15px]">
                                    <span>Время <span class="text-[12px] text-[#999]">(необязательно)</span></span>
                                    <input type="time" wire:model="deadlineTime" aria-label="Время срока" class="min-w-0 max-w-full rounded-xl border-0 bg-[#F4F4F4] px-3 py-2 text-[16px]">
                                </label>
                                <button x-show="$wire.deadlineTime" type="button" @click="$wire.deadlineTime = ''" class="min-h-10 text-[14px] text-[#317ab4]">Убрать время</button>
                            </div>
                        </div>

                        <div x-show="activeSetting === 'planning'" x-cloak class="space-y-4">
                            <label class="block space-y-2 text-[15px] font-medium">
                                <span>Начало</span>
                                <input type="datetime-local" wire:model="plannedStart" @change="if (!$event.target.value) $wire.durationMinutes = null" aria-label="Начало задачи" class="block min-h-12 w-full min-w-0 max-w-full rounded-xl border-0 bg-[#F4F4F4] px-3 py-2 text-[16px]">
                            </label>
                            <div x-show="$wire.plannedStart">
                                <div class="mb-2 flex items-center justify-between gap-2">
                                    <span class="text-[15px] font-medium">Длительность</span>
                                    <button type="button" @click="$wire.durationMinutes = null" class="text-[13px] text-[#317ab4]">Не указана</button>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @foreach([5, 15, 30, 45, 60, 90, 120, 180, 240] as $minutes)
                                        <button type="button" @click="$wire.durationMinutes = {{ $minutes }}" :class="Number($wire.durationMinutes) === {{ $minutes }} ? 'bg-[#E3EFF9] text-[#317ab4]' : 'bg-[#F4F4F4] text-[#333]'" class="min-h-10 rounded-full px-3 text-[14px]" x-text="durationLabel({{ $minutes }})"></button>
                                    @endforeach
                                </div>
                            </div>
                            <button type="button" @click="$wire.plannedStart = null; $wire.durationMinutes = null" x-show="$wire.plannedStart" class="min-h-10 text-[14px] text-[#317ab4]">Убрать начало и длительность</button>
                        </div>

                        <div x-show="activeSetting === 'assignees'" x-cloak>
                            <label class="mb-2 flex min-h-11 items-center gap-2 rounded-xl bg-[#F4F4F4] px-3">
                                <x-heroicon-o-magnifying-glass class="size-5 text-[#858585]" />
                                <input type="search" x-model="search" placeholder="Найти сотрудника" aria-label="Найти исполнителя" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[16px] outline-none">
                            </label>
                            <div class="divide-y divide-[#F1F1F1]">
                                @foreach($peopleOptions as $person)
                                    <button type="button" x-show="matches(@js($person['name']))" @click="toggleAssignee({{ $person['id'] }})" :aria-pressed="hasAssignee({{ $person['id'] }})" class="flex min-h-12 w-full items-center justify-between gap-3 py-2 text-left text-[16px]">
                                        <span>{{ (int) auth()->id() === $person['id'] ? 'Я · '.$person['name'] : $person['name'] }}</span>
                                        <span :class="hasAssignee({{ $person['id'] }}) ? 'border-[#317ab4] bg-[#317ab4] text-white' : 'border-[#D0D0D0] text-transparent'" class="flex size-[22px] shrink-0 items-center justify-center rounded-md border">
                                            <x-heroicon-o-check class="size-4" />
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                            <p x-show="!people.some(person => matches(person.name))" class="py-3 text-center text-[14px] text-[#777]">Никого не найдено</p>
                        </div>

                        <div x-show="activeSetting === 'category'" x-cloak class="space-y-2">
                            <input type="text" wire:model="category" maxlength="60" placeholder="Название категории" aria-label="Категория" class="min-h-12 w-full rounded-xl border-0 bg-[#F4F4F4] px-3 text-[16px]">
                            <button type="button" @click="$wire.category = ''; closeSetting()" class="flex min-h-11 w-full items-center justify-between text-left text-[15px]">
                                <span>Без категории</span>
                                <span x-show="!$wire.category" class="shrink-0"><x-heroicon-o-check class="size-5 text-[#317ab4]" /></span>
                            </button>
                            @foreach($this->categorySuggestions as $suggestion)
                                <button type="button" @click="$wire.category = @js($suggestion); closeSetting()" class="flex min-h-11 w-full items-center justify-between gap-3 border-t border-[#F1F1F1] text-left text-[15px]">
                                    <span class="min-w-0 truncate">{{ $suggestion }}</span>
                                    <span x-show="$wire.category === @js($suggestion)" class="shrink-0"><x-heroicon-o-check class="size-5 shrink-0 text-[#317ab4]" /></span>
                                </button>
                            @endforeach
                        </div>

                        <div x-show="activeSetting === 'repeat'" x-cloak>
                            <div class="divide-y divide-[#F1F1F1]">
                                @foreach($repeatOptions as $repeatId => $label)
                                    <button type="button" @click="$wire.repeatRule = @js($repeatId)" :aria-pressed="$wire.repeatRule === @js($repeatId)" class="flex min-h-12 w-full items-center justify-between gap-3 text-left text-[16px]">
                                        <span>{{ $label }}</span>
                                        <span x-show="$wire.repeatRule === @js($repeatId)" class="shrink-0"><x-heroicon-o-check class="size-5 text-[#317ab4]" /></span>
                                    </button>
                                @endforeach
                            </div>
                            <div x-show="$wire.repeatRule === 'custom'" class="grid grid-cols-7 gap-1 py-3" role="group" aria-label="Дни повтора">
                                @foreach($weekdayLabels as $day => $label)
                                    <label class="flex min-h-11 cursor-pointer items-center justify-center rounded-xl bg-[#F4F4F4] text-[13px] font-medium has-[:checked]:bg-[#E3EFF9] has-[:checked]:text-[#317ab4]">
                                        <input type="checkbox" wire:model="repeatWeekdays" value="{{ $day }}" class="sr-only">{{ $label }}
                                    </label>
                                @endforeach
                            </div>
                            <p x-show="$wire.repeatRule !== 'none' && !$wire.plannedStart && !$wire.deadlineDate" class="pb-2 pt-3 text-[13px] text-[#777]">Первая задача появится в ближайший выбранный день.</p>
                        </div>

                        <div x-show="activeSetting === 'reminder'" x-cloak>
                            <div class="divide-y divide-[#F1F1F1]">
                                @foreach($reminderOptions as $reminderId => $label)
                                    <button type="button" @click="$wire.reminderPolicy = @js($reminderId)" :aria-pressed="$wire.reminderPolicy === @js($reminderId)" class="flex min-h-12 w-full items-center justify-between gap-3 text-left text-[16px]">
                                        <span>{{ $label }}</span>
                                        <span x-show="$wire.reminderPolicy === @js($reminderId)" class="shrink-0"><x-heroicon-o-check class="size-5 text-[#317ab4]" /></span>
                                    </button>
                                @endforeach
                            </div>
                            <p x-show="$wire.reminderPolicy === 'auto'" class="py-2 text-[13px] text-[#777]">В начале задачи или в указанный час срока. Без времени — без напоминания.</p>
                            <label x-show="$wire.reminderPolicy === 'custom'" class="block space-y-2 py-2 text-[15px]">
                                <span>Дата и время</span>
                                <input type="datetime-local" wire:model="reminderAt" class="block min-h-12 w-full min-w-0 max-w-full rounded-xl border-0 bg-[#F4F4F4] px-3 text-[16px]">
                            </label>
                        </div>

                        <div x-show="activeSetting === 'priority'" x-cloak class="divide-y divide-[#F1F1F1]">
                            @foreach($priorityOptions as $priorityId => $label)
                                <button type="button" @click="$wire.priority = @js($priorityId); closeSetting()" :aria-pressed="$wire.priority === @js($priorityId)" class="flex min-h-12 w-full items-center justify-between gap-3 text-left text-[16px]">
                                    <span>{{ $label }}</span>
                                    <span x-show="$wire.priority === @js($priorityId)" class="shrink-0"><x-heroicon-o-check class="size-5 text-[#317ab4]" /></span>
                                </button>
                            @endforeach
                        </div>

                        @if(in_array($type, ['control','coaching'], true))
                            <div x-show="activeSetting === 'subject'" x-cloak wire:key="subject-picker-{{ $type }}">
                                <input type="search" x-model="search" placeholder="Найти сотрудника" aria-label="Найти сотрудника" class="mb-2 min-h-11 w-full rounded-xl border-0 bg-[#F4F4F4] px-3 text-[16px]">
                                <button type="button" wire:click="selectTaskSubject(null)" @click="closeSetting()" class="min-h-12 w-full text-left text-[15px] text-[#777]">Не выбран</button>
                                @foreach($subjectOptions as $person)
                                    <button type="button" x-show="matches(@js($person->name))" wire:click="selectTaskSubject({{ $person->id }})" @click="closeSetting()" class="flex min-h-12 w-full items-center justify-between gap-3 border-t border-[#F1F1F1] text-left text-[16px]">
                                        <span>{{ $person->name }}</span>
                                        <span x-show="Number($wire.subjectEmployeeId) === {{ $person->id }}" class="shrink-0"><x-heroicon-o-check class="size-5 text-[#317ab4]" /></span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        @if(in_array($type, ['cleaning','control','antigoccia','inventory'], true))
                            <div x-show="activeSetting === 'apartment'" x-cloak wire:key="apartment-picker-{{ $type }}">
                                <input type="search" x-model="search" placeholder="Найти квартиру" aria-label="Найти квартиру" class="mb-2 min-h-11 w-full rounded-xl border-0 bg-[#F4F4F4] px-3 text-[16px]">
                                <button type="button" wire:click="selectTaskApartment(null)" @click="closeSetting()" class="min-h-12 w-full text-left text-[15px] text-[#777]">Не выбрана</button>
                                @foreach($apartmentOptions as $apartment)
                                    <button type="button" x-show="matches(@js($apartment['name']))" wire:click="selectTaskApartment({{ $apartment['id'] }})" @click="closeSetting()" class="flex min-h-12 w-full items-center justify-between gap-3 border-t border-[#F1F1F1] text-left text-[16px]">
                                        <span>{{ $apartment['name'] }}</span>
                                        <span x-show="Number($wire.apartmentId) === {{ $apartment['id'] }}" class="shrink-0"><x-heroicon-o-check class="size-5 text-[#317ab4]" /></span>
                                    </button>
                                @endforeach
                            </div>
                        @endif

                        <div x-show="activeSetting === 'subtask'" x-cloak>
                            @foreach($subtasks as $index => $subtask)
                                <div x-show="subtaskIndex === {{ $index }}" wire:key="subtask-deadline-picker-{{ $subtask['key'] ?? $index }}" class="space-y-2">
                                    <label class="block space-y-2 text-[15px]">
                                        <span>Дата и время</span>
                                        <input type="datetime-local" wire:model="subtasks.{{ $index }}.deadline_at" class="block min-h-12 w-full min-w-0 max-w-full rounded-xl border-0 bg-[#F4F4F4] px-3 text-[16px]">
                                    </label>
                                    <button type="button" @click="$wire.subtasks[{{ $index }}].deadline_at = null; closeSetting()" class="min-h-10 text-[14px] text-[#317ab4]">Без срока</button>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <button type="button" @click="closeSetting()" class="mt-4 flex min-h-12 w-full items-center justify-center rounded-2xl bg-[#2A1F1A] text-[16px] font-semibold text-white">Готово</button>
                </div>
            </x-ui.bottom-sheet>
            </div>

            <x-mobile.page-action-bar class="tris-form-actions" :back="route('page-home')">
                <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" wire:target="createTask">
                    <span wire:loading.remove wire:target="createTask">Создать задачу</span>
                    <span wire:loading wire:target="createTask">Создаём…</span>
                </button>
            </x-mobile.page-action-bar>
        </form>
    </div>
    @else
    <div class="min-h-0 flex-1 overflow-y-auto rounded-t-[40px] bg-white p-[20px]">

        <div>
             <h1 class="">   {{ $this->greetingTitle }} </h1>
             <h2> {{ $this->greetingText }}</h2>
         
      
            </p>
        </div>

        <div class="mt-[18px] flex gap-[7px]" role="group" aria-label="Исполнители задач">
            <button type="button" wire:click="$set('mineOnly', false)"
                aria-pressed="{{ $mineOnly ? 'false' : 'true' }}"
                class="rounded-full px-[12px] py-[7px] text-[13px]"
                style="background: {{ !$mineOnly ? '#111111' : '#F2F2F2' }}; color: {{ !$mineOnly ? '#FFFFFF' : '#111111' }};">
                Все задачи
            </button>
            <button type="button" wire:click="$set('mineOnly', true)"
                aria-pressed="{{ $mineOnly ? 'true' : 'false' }}"
                class="rounded-full px-[12px] py-[7px] text-[13px]"
                style="background: {{ $mineOnly ? '#111111' : '#F2F2F2' }}; color: {{ $mineOnly ? '#FFFFFF' : '#111111' }};">
                Мои задачи
            </button>
        </div>

        @if (!$mineOnly && $this->canCreateTasks)
            <label class="mt-[10px] flex items-center gap-2 rounded-[16px] bg-[#F2F2F2] px-3 py-1">
                <span class="shrink-0 text-[13px] text-[#555]">Исполнитель</span>
                <select wire:model.live="assigneeFilterId" class="min-w-0 flex-1 border-0 bg-transparent text-[14px] focus:ring-0" aria-label="Фильтр по исполнителю">
                    <option value="">Все сотрудники</option>
                    @foreach($this->assigneeFilterOptions as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif

        @if ($this->boards->isNotEmpty())
            <div class="mt-[10px] flex gap-[7px] overflow-x-auto no-scrollbar" role="group" aria-label="Группы задач">
                <button
                    type="button"
                    wire:click="$set('boardFilterId', null)"
                    class="shrink-0 rounded-full px-[12px] py-[7px] text-[13px]"
                    style="background: {{ $boardFilterId === null ? '#111111' : '#F2F2F2' }}; color: {{ $boardFilterId === null ? '#FFFFFF' : '#111111' }};"
                >
                    Все группы
                </button>

                @foreach ($this->boards as $board)
                    <button
                        type="button"
                        wire:click="$set('boardFilterId', {{ $board->id }})"
                        class="shrink-0 rounded-full px-[12px] py-[7px] text-[13px]"
                        style="background: {{ $boardFilterId === $board->id ? '#111111' : '#F2F2F2' }}; color: {{ $boardFilterId === $board->id ? '#FFFFFF' : '#111111' }};"
                    >
                        {{ $board->title }}
                    </button>
                @endforeach
            </div>
        @endif

        @php
            $tasksPage = $this->tasks;
        @endphp
        <div class="mt-[18px] grid grid-cols-2 gap-[10px]">
            @forelse ($tasksPage as $task)
             <a
    href="{{ route('page-tasks.show', $task) }}"
    class="relative flex aspect-square flex-col justify-between overflow-hidden rounded-[30px] p-[14px] transition active:scale-[0.99]"
    style="background: {{ $this->taskBackground($task) }};"
>
    <div>
        <div class="mb-[10px] flex items-center justify-between gap-[8px]">
            <span class="rounded-full bg-white/75 px-[9px] py-[5px] text-[11px] font-medium leading-none text-[#111111]">
                {{ $this->taskBadge($task) }}
            </span>

            @if ($task->deadline_at)
                <span class="rounded-full bg-white/75 px-[9px] py-[5px] text-[11px] leading-none text-[#111111]">
                    {{ $task->deadline_at->format('H:i') }}
                </span>
            @endif
        </div>

        <p class="line-clamp-3 text-[18px] font-semibold leading-[1.04] tracking-[-0.04em] text-[#111111]">
            {{ $task->title }}
        </p>
    </div>

    <div>
        <p class="mb-[9px] truncate text-[12px] leading-none text-black/45">
            {{ $task->board?->title ?? 'Разовая задача' }}
        </p>

        <div class="flex items-end justify-between gap-[8px]">
            <span class="min-w-0 flex-1 line-clamp-2 text-[11px] font-medium leading-[1.25] text-[#111111]"
                title="{{ $task->assigneeNames() }}">
                {{ $task->assigneeNames() }}
            </span>

            <div class="flex shrink-0 gap-[5px]">
                @if ($task->checklist_items_count > 0)
                    <span class="rounded-full bg-white/75 px-[8px] py-[5px] text-[10px] leading-none text-[#111111]">
                        {{ $task->done_checklist_items_count }}/{{ $task->checklist_items_count }}
                    </span>
                @endif

                @if ($task->comments_count > 0)
                    <span class="rounded-full bg-white/75 px-[8px] py-[5px] text-[10px] leading-none text-[#111111]">
                        💬 {{ $task->comments_count }}
                    </span>
                @endif
            </div>
        </div>
    </div>
</a>
            @empty
                <div class="col-span-2 rounded-[28px] bg-[#F1F1F1] p-[18px]">
                    <p class="text-[18px] font-semibold leading-none">
                        Задач пока нет
                    </p>

                    <p class="mt-[8px] text-[14px] leading-[1.25] text-black/45">
                        {{ $mineOnly ? 'Нет активных задач, назначенных тебе.' : 'Нет активных задач в выбранной группе.' }}
                    </p>

                    @if ($this->canCreateTasks)
                        <x-ui.button
                            type="button"
                            wire:click="openCreateTask"
                            class="mt-[14px]"
                        >
                            Создать задачу
                        </x-ui.button>
                    @endif
                </div>
            @endforelse
        </div>
        <x-mobile.pagination :paginator="$tasksPage" class="mt-5" />
    </div>

    <div class="border-t border-[#E3EAF0] bg-white/95 px-5 pb-5 pt-4 backdrop-blur supports-[backdrop-filter]:bg-white/80">
        <div class="mb-[10px] grid grid-cols-2 gap-[10px]">
            <x-ui.button
                href="{{ route('page-tasks.rooms') }}"
                variant="secondary"
            >
                Доски
            </x-ui.button>

            @if ($this->canCreateTasks)
                <x-ui.button
                    type="button"
                    wire:click="openCreateTask"
                    variant="secondary"
                >
                    Создать
                </x-ui.button>
            @else
                <x-ui.button
                    href="{{ route('page-tasks.rooms') }}"
                    variant="secondary"
                >
                    Работа
                </x-ui.button>
            @endif
        </div>

        <x-ui.button
            href="{{ route('page-tasks.calendar') }}"
            variant="primary"
        >
            Календарь
        </x-ui.button>
    </div>

    @endif
</div>
