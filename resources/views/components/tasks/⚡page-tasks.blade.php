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
            $date = request()->validate([
                'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            ])['date'];

            $this->deadlineDate = $date;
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
            $peopleOptions = $members->map(fn ($person) => ['id' => $person->id, 'name' => (string) $person->name, 'thumbnail' => $person->avatar_url])->values()->all();
        @endphp
        <form wire:submit="createTask" class="mx-auto max-w-[640px] px-5 pb-24 pt-[max(32px,env(safe-area-inset-top))]">
    @if($errors->any())
        <div role="alert" class="mb-3 space-y-1 rounded-2xl bg-[#FFF1F0] px-4 py-3 text-[13px] text-[#C53B32]">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <section class="border-b border-dashed border-[#DDD] pb-5" aria-label="Текст задачи">
        <div class="@error('title') rounded-2xl bg-[#FFF1F0] @enderror">
            <label for="task-title" class="sr-only">Название задачи</label>
            <input id="task-title" type="text" wire:model="title" maxlength="255"
                placeholder="Что нужно сделать?" aria-label="Название задачи"
                class="block min-h-12 w-full border-0 bg-transparent p-0 text-[28px] font-semibold leading-[1.2] tracking-[-0.035em] text-[#2A1F1A] outline-none placeholder:font-normal placeholder:text-black/35 focus-visible:ring-2 focus-visible:ring-[#B8CFE2]" />
            @error('title')<p role="alert" class="mt-1 text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        </div>
        <div class="mt-3">
            <label for="task-description" class="sr-only">Описание</label>
            <textarea id="task-description" wire:model="description" rows="2" maxlength="2000"
                placeholder="Добавить описание" aria-label="Описание задачи"
                class="block min-h-12 w-full resize-y border-0 bg-transparent p-0 text-[16px] leading-[1.4] text-[#2A1F1A]/75 outline-none placeholder:text-black/35 focus-visible:ring-2 focus-visible:ring-[#B8CFE2]"></textarea>
            @error('description')<p role="alert" class="mt-1 text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        </div>
    </section>

    <section class="border-b border-dashed border-[#DDD] py-3" aria-label="Тип и категория">
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span class="flex items-center gap-3"><x-mobile.task-icon :type="$type" class="size-6 shrink-0" />Тип</span>
            <select wire:model.live="type" class="min-w-0 max-w-[62%] rounded-xl bg-[#F6F6F6] px-3 py-2 text-[15px]">
                <option value="general">Задача</option>
                <option value="event">Событие</option>
                <optgroup label="Рабочие действия">
                    @foreach(\App\Models\Task::TYPES as $key => $label)
                        @continue(in_array($key, ['general', 'event'], true))
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </optgroup>
            </select>
        </label>
        @if(in_array($type, ['control', 'coaching'], true))
            <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]" wire:key="subject-{{ $type }}">
                <span>Сотрудник</span>
                <select wire:model="subjectEmployeeId" class="min-w-0 max-w-[62%] rounded-xl bg-[#F6F6F6] px-3 py-2 text-[15px]">
                    <option value="">Не выбран</option>
                    @foreach(\App\Models\User::query()->activeStaff()->whereIn('role', $type === 'coaching' ? ['cleaner'] : ['cleaner', 'supervisor'])->orderBy('name')->get(['id','name']) as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        @if(in_array($type, ['cleaning', 'control', 'antigoccia', 'inventory'], true))
            <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]" wire:key="apartment-{{ $type }}">
                <span>Квартира</span>
                <select wire:model="apartmentId" class="min-w-0 max-w-[62%] rounded-xl bg-[#F6F6F6] px-3 py-2 text-[15px]">
                    <option value="">Не выбрана</option>
                    @foreach(app(\App\Services\Apartments\ApartmentAccessService::class)->visibleQuery(auth()->user())->where('is_active', true)->get() as $apartment)
                        <option value="{{ $apartment->id }}">{{ $apartment->workLabel() }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span class="flex items-center gap-3"><x-heroicon-o-tag class="size-6 text-[#858585]" />Категория</span>
            <input wire:model="category" list="task-category-suggestions" maxlength="60" placeholder="Без категории" class="min-w-0 max-w-[62%] rounded-xl bg-[#F6F6F6] px-3 py-2 text-right text-[16px]">
            <datalist id="task-category-suggestions">
                @foreach($this->categorySuggestions as $suggestion)
                    <option value="{{ $suggestion }}"></option>
                @endforeach
            </datalist>
        </label>
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span class="flex items-center gap-3"><x-heroicon-o-star class="size-6 text-[#858585]" />Приоритет</span>
            <select wire:model="priority" class="min-w-0 rounded-xl bg-[#F6F6F6] px-3 py-2 text-[15px]">
                <option value="normal">Обычная</option>
                <option value="high">Важная</option>
            </select>
        </label>
    </section>

    <section class="border-b border-dashed border-[#DDD] py-2" aria-label="Исполнители">
        <div wire:key="task-focus-person" x-data="trisFocusField" data-focus-field="search" data-focus-action="selectTaskAssignees"
            data-focus-props="{{ json_encode(['id'=>'task-assignee','label'=>'Исполнители','placeholder'=>'Выбрать исполнителей','kind'=>'person','items'=>$peopleOptions,'multiple'=>true,'modelValue'=>array_values($assigneeIds),'disabled'=>count($peopleOptions)===0,'error'=>$errors->first('assigneeIds')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
            <div wire:ignore data-focus-field-mount></div>
        </div>
    </section>

    <section class="border-b border-dashed border-[#DDD] py-3" aria-label="Срок"
        x-data="{ withTime: @js(filled($deadlineTime)) }" @task-deadline-cleared.window="withTime = false">
        <div class="flex min-h-11 items-center gap-3 text-[16px] font-medium">
            <x-heroicon-o-calendar-days class="size-6 text-[#858585]" /> Срок
        </div>
        <div class="flex flex-wrap gap-2 py-2">
            <button type="button" wire:click="setDeadlineToday" class="min-h-11 rounded-full bg-[#F5F5F5] px-4 text-[14px]">Сегодня</button>
            <button type="button" wire:click="setDeadlineTomorrow" class="min-h-11 rounded-full bg-[#F5F5F5] px-4 text-[14px]">Завтра</button>
            <button type="button" wire:click="clearDeadline" class="min-h-11 rounded-full bg-[#F5F5F5] px-4 text-[14px]">Без срока</button>
        </div>
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span>Дата</span>
            <input type="date" wire:model.live="deadlineDate" aria-label="Дата срока"
                class="min-w-0 rounded-xl border border-[#E5E5E5] bg-white px-3 py-2 text-[16px]">
        </label>
        @error('deadlineDate')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span>Указать время</span>
            <input type="checkbox" x-model="withTime" :disabled="!$wire.deadlineDate"
                @change="if (!withTime) $wire.set('deadlineTime', '', false)"
                class="size-5 rounded text-[#317ab4]">
        </label>
        <div x-show="withTime && $wire.deadlineDate" x-cloak>
            <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
                <span>Время</span>
                <input type="time" wire:model="deadlineTime" :required="withTime" aria-label="Время срока"
                    class="min-w-0 rounded-xl border border-[#E5E5E5] bg-white px-3 py-2 text-[16px]">
            </label>
            @error('deadlineTime')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        </div>
    </section>

    <section wire:key="task-planning-details" class="border-b border-dashed border-[#DDD] py-3" aria-label="Планирование">
        <div class="flex min-h-11 items-center gap-3 text-[16px] font-medium">
            <x-heroicon-o-clock class="size-6 text-[#858585]" />Начало и длительность
        </div>
        <label class="flex min-h-12 flex-wrap items-center justify-between gap-2 text-[15px]">
            <span>Начало</span>
            <input type="datetime-local" wire:model="plannedStart" aria-label="Начало задачи" @required($type === 'event') class="min-w-0 max-w-full rounded-xl border border-[#E5E5E5] bg-white px-3 py-2 text-[16px]">
        </label>
        @error('plannedStart')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span>Длительность</span>
            <select wire:model="durationMinutes" aria-label="Длительность задачи" class="min-w-0 rounded-xl border border-[#E5E5E5] bg-white px-3 py-2 text-[16px]">
                <option value="">Не указана</option>
                @foreach([5, 15, 30, 45, 60, 90, 120, 180, 240] as $minutes)
                    <option value="{{ $minutes }}">{{ $minutes < 60 ? $minutes.' мин' : ($minutes % 60 === 0 ? ($minutes / 60).' ч' : intdiv($minutes, 60).' ч '.($minutes % 60).' мин') }}</option>
                @endforeach
            </select>
        </label>
        @error('durationMinutes')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        @if($type === 'general')
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span>Повтор</span>
            <select wire:model.live="repeatRule" aria-label="Повтор задачи" class="min-w-0 rounded-xl border border-[#E5E5E5] bg-white px-3 py-2 text-[16px]">
                <option value="none">Не повторять</option>
                @foreach(\App\Services\Tasks\TaskRecurrenceService::RULES as $rule => $label)
                    <option value="{{ $rule }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @if($repeatRule === 'custom')
            <div class="grid grid-cols-7 gap-1 py-2" role="group" aria-label="Дни повтора">
                @foreach([1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'] as $day => $label)
                    <label class="flex min-h-11 cursor-pointer items-center justify-center rounded-full bg-[#F5F5F5] text-[13px] has-[:checked]:bg-[#DCEBFC]">
                        <input type="checkbox" wire:model="repeatWeekdays" value="{{ $day }}" class="sr-only">
                        {{ $label }}
                    </label>
                @endforeach
            </div>
        @endif
        @if($repeatRule !== 'none' && blank($plannedStart) && blank($deadlineDate))
            <p class="py-1 text-[13px] text-[#777]">Первая задача появится в ближайший выбранный день, без конкретного времени.</p>
        @endif
        @error('repeatRule')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        @error('repeatWeekdays')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        @endif
    </section>

    <section class="border-b border-dashed border-[#DDD] py-3" aria-label="Напоминание">
        <label class="flex min-h-12 items-center justify-between gap-3 text-[15px]">
            <span class="flex items-center gap-3"><x-heroicon-o-bell class="size-6 text-[#858585]" />Напоминание</span>
            <select wire:model.live="reminderPolicy" class="min-w-0 max-w-[60%] rounded-xl bg-[#F6F6F6] px-3 py-2 text-[15px]">
                <option value="auto">По времени задачи</option>
                <option value="none">Нет</option>
                <option value="custom">Выбрать время</option>
            </select>
        </label>
        @if($reminderPolicy === 'custom')
            <label class="flex min-h-12 flex-wrap items-center justify-between gap-3 text-[15px]">
                <span>Когда</span>
                <input type="datetime-local" wire:model="reminderAt" class="min-w-0 max-w-full rounded-xl bg-[#F6F6F6] px-3 py-2 text-[16px]" required>
            </label>
            @error('reminderAt')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        @elseif($reminderPolicy === 'auto')
            <p class="pl-9 text-[13px] text-[#777]">В начале задачи или в указанный час срока. Без времени — без напоминания.</p>
        @endif
    </section>

    <section class="py-3" aria-label="Подзадачи">
        <div class="flex min-h-12 items-center justify-between gap-3 text-[16px] font-medium">
            <span class="flex items-center gap-3"><x-heroicon-o-list-bullet class="size-6 text-[#858585]" />Подзадачи</span>
            <button type="button" wire:click="addSubtask" @disabled(count($subtasks) >= 30) class="flex min-h-11 items-center gap-1 rounded-full px-3 text-[#317ab4]"><x-heroicon-o-plus class="size-5" />Добавить</button>
        </div>
        @foreach($subtasks as $index => $subtask)
            <div wire:key="new-subtask-{{ $subtask['key'] ?? $index }}" class="mb-2 rounded-2xl bg-[#F6F6F6] p-3">
                <div class="flex items-center gap-2">
                    <input type="text" wire:model="subtasks.{{ $index }}.title" maxlength="255" placeholder="Название подзадачи" class="min-w-0 flex-1 bg-transparent text-[16px]">
                    <button type="button" wire:click="removeSubtask({{ $index }})" aria-label="Удалить подзадачу" class="flex size-11 items-center justify-center text-[#999]"><x-heroicon-o-x-mark class="size-5" /></button>
                </div>
                <label class="flex min-h-11 flex-wrap items-center justify-between gap-2 text-[13px] text-[#777]">
                    <span>Срок (необязательно)</span>
                    <input type="datetime-local" wire:model="subtasks.{{ $index }}.deadline_at" class="min-w-0 max-w-full rounded-xl bg-white px-2 py-2 text-[16px] text-[#2A1F1A]">
                </label>
            </div>
        @endforeach
    </section>

    <x-mobile.page-action-bar class="tris-form-actions" :back="route('page-home')">
        <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" wire:target="createTask"><span wire:loading.remove wire:target="createTask">Создать задачу</span><span wire:loading wire:target="createTask">Создаём…</span></button>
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
