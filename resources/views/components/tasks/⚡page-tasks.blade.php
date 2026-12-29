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
    public ?string $deadlineAt = '';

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

public function setDeadlineToday(): void
{
    $this->deadlineAt = now()->setTime(18, 0)->format('Y-m-d\TH:i');
}

public function setDeadlineTomorrow(): void
{
    $this->deadlineAt = now()->addDay()->setTime(18, 0)->format('Y-m-d\TH:i');
}

public function clearDeadline(): void
{
    $this->deadlineAt = '';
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

        if (request()->boolean('planner')) {
            $date = request()->validate([
                'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            ])['date'];

            $this->deadlineAt = CarbonImmutable::parse($date, 'Europe/Rome')->setTime(18, 0)->format('Y-m-d\\TH:i');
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
        $this->priority = 'normal';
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
        $this->validate([
            'boardId' => ['nullable', 'exists:task_boards,id'],
            'columnId' => ['nullable', 'exists:task_board_columns,id'],
            'assigneeIds' => ['array'],
            'assigneeIds.*' => ['exists:users,id'],
            'title' => ['required', 'string', 'max:255'],
            'subtasks' => ['array', 'list'],
            'subtasks.*.title' => ['required', 'string', 'max:255'],
            'subtasks.*.deadline_at' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', 'in:'.implode(',', array_keys(Task::TYPES))],
            'apartmentId' => ['nullable', 'integer', 'exists:apartments,id'],
            'subjectEmployeeId' => ['nullable', 'integer', 'exists:users,id'],
            'priority' => ['required', 'in:low,normal,high,urgent'],
            'deadlineAt' => ['nullable', 'date'],
        ], [
            'subtasks.*.title.required' => 'Заполни или удали пустую подзадачу.',
            'subtasks.*.title.max' => 'В подзадаче допустимо до 255 символов.',
            'title.required' => 'Напиши название задачи.',
            'title.max' => 'Название слишком длинное.',
            'description.max' => 'Описание слишком длинное.',
        ]);

        if ($this->apartmentId !== null) {
            abort_unless(app(ApartmentAccessService::class)->visibleQuery(Auth::user())->whereKey($this->apartmentId)->exists(), 403);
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
                'deadline_at' => $this->deadlineAt ?: null,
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

            return $task;
        });

        $telegram->notifyTaskAssignees(
            $task->load(['assignees', 'assignee', 'room', 'board', 'column'])
        );

        $this->title = '';
        $this->description = '';
        $this->subtasks = [];
        $this->deadlineAt = '';
        $this->priority = 'normal';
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
            $apartmentOptions = app(ApartmentAccessService::class)->visibleQuery(auth()->user())->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($apartment) => ['id' => $apartment->id, 'name' => (string) $apartment->name])->values()->all();
            array_unshift($apartmentOptions, ['id' => '', 'name' => 'Без квартиры']);
            $subjectOptions = User::query()->activeStaff()->whereIn('role', $type === 'coaching' ? ['cleaner'] : ['cleaner', 'supervisor'])->orderBy('name')->get()->map(fn ($person) => ['id' => $person->id, 'name' => (string) $person->name, 'thumbnail' => $person->avatar_url])->values()->all();
            array_unshift($subjectOptions, ['id' => '', 'name' => 'Не выбран']);
            $deadlineLabel = blank($deadlineAt) ? 'Без срока' : (strtotime($deadlineAt) !== false ? date('d.m.Y · H:i', strtotime($deadlineAt)) : 'Выбрать дату');
        @endphp
        <form wire:submit="createTask" class="mx-auto max-w-[640px] px-5 pb-8 pt-[max(24px,env(safe-area-inset-top))]">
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

    <section class="divide-y divide-[#EEEEEE] border-b border-dashed border-[#DDD] py-2" aria-label="Параметры задачи">
            <button type="button" data-sheet-open="tris-sheet-task-type" aria-controls="tris-sheet-task-type" aria-haspopup="dialog"
                class="flex min-h-14 w-full items-center gap-3 text-left text-[16px]">
                <span class="flex min-w-0 flex-1 items-center gap-3"><x-mobile.task-icon :type="$type" class="size-6 shrink-0" />Тип задачи</span>
                <span class="text-right text-[15px] font-medium text-[#777]">{{ Task::TYPES[$type] ?? 'Обычная задача' }}</span>
                <x-heroicon-o-chevron-right class="size-4 text-[#999]" />
            </button>
            <div class="py-2.5">
                <label for="task-deadline" class="relative flex min-h-11 items-center justify-between gap-3 text-[16px] font-medium">
                    <span class="flex shrink-0 items-center gap-3"><x-heroicon-o-calendar-days class="size-6 text-[#858585]" />Срок</span>
                    <span class="flex min-w-0 items-center gap-2 text-right text-[15px] tabular-nums text-[#777]">{{ $deadlineLabel }}<x-heroicon-o-chevron-right class="size-4 text-[#999]" /></span>
                    <input id="task-deadline" type="datetime-local" wire:model.live="deadlineAt" aria-label="Срок выполнения"
                        class="absolute inset-0 h-full w-full cursor-pointer opacity-0" onclick="if (this.showPicker) { try { this.showPicker() } catch (_) {} }">
                </label>
                <div class="flex flex-wrap gap-1.5 pb-1">
                    <button type="button" wire:click="setDeadlineToday" class="min-h-11 rounded-full bg-[#F5F5F5] px-4 text-[13px]">Сегодня</button>
                    <button type="button" wire:click="setDeadlineTomorrow" class="min-h-11 rounded-full bg-[#F5F5F5] px-4 text-[13px]">Завтра</button>
                    @if(filled($deadlineAt))<button type="button" wire:click="clearDeadline" class="min-h-11 rounded-full bg-[#F5F5F5] px-4 text-[13px]">Без срока</button>@endif
                </div>
            </div>
            <div wire:key="task-focus-person" x-data="trisFocusField" data-focus-field="search" data-focus-action="selectTaskAssignees"
                data-focus-props="{{ json_encode(['id'=>'task-assignee','label'=>'Исполнитель','placeholder'=>'Выбрать исполнителя','kind'=>'person','items'=>$peopleOptions,'multiple'=>true,'modelValue'=>array_values($assigneeIds),'disabled'=>count($peopleOptions)===0,'error'=>$errors->first('assigneeIds')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                <div wire:ignore data-focus-field-mount></div>
            </div>
            @if(in_array($type, ['control', 'coaching'], true))
                <div wire:key="task-focus-subject-{{ $type }}" x-data="trisFocusField" data-focus-field="search" data-focus-action="selectTaskSubject"
                    data-focus-props="{{ json_encode(['id'=>'task-subject','label'=>$type === 'coaching' ? 'Сотрудник для коучинга' : 'Кого проверить','placeholder'=>'Выбрать сотрудника','kind'=>'person','items'=>$subjectOptions,'modelValue'=>$subjectEmployeeId ?? '','error'=>$errors->first('subjectEmployeeId')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                    <div wire:ignore data-focus-field-mount></div>
                </div>
            @endif
            <div wire:key="task-focus-apartment" x-data="trisFocusField" data-focus-field="search" data-focus-action="selectTaskApartment"
                data-focus-props="{{ json_encode(['id'=>'task-apartment','label'=>'Квартира','placeholder'=>'Выбрать квартиру','kind'=>'apartment','items'=>$apartmentOptions,'modelValue'=>$apartmentId ?? '','error'=>$errors->first('apartmentId')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                <div wire:ignore data-focus-field-mount></div>
            </div>
    </section>

    <section class="border-b border-dashed border-[#DDD] py-3" aria-label="Подзадачи">
        <div x-data="{ rows: $wire.entangle('subtasks'), timeOpen: {}, nextKey: 0 }">
            <template x-for="(row, i) in rows" :key="row._key">
                <div class="border-b border-[#EEEEEE] py-1">
                    <div class="flex min-h-11 items-center gap-2">
                        <input type="checkbox" disabled aria-hidden="true" class="size-5 shrink-0">
                        <input type="text" x-model="row.title" maxlength="255" aria-label="Подзадача" placeholder="Подзадача" data-subtask-title
                            class="min-h-11 min-w-0 flex-1 border-0 bg-transparent p-0 text-[16px] text-[#2A1F1A] outline-none placeholder:text-black/35 focus:ring-0" @keydown.enter.prevent>
                        <button type="button" class="grid size-11 shrink-0 place-items-center rounded-full text-[#858585]"
                            :aria-label="'Удалить подзадачу '+(i+1)" @click="rows.splice(i,1); delete timeOpen[row._key]">
                            <x-heroicon-o-x-mark class="size-4" />
                        </button>
                    </div>
                    <template x-if="timeOpen[row._key] || row.deadline_at">
                        <label class="flex min-h-10 items-center justify-between gap-3 border-t border-[#F0F0F0] text-[12px]">
                            <span class="text-[#777]">Срок подзадачи</span>
                            <input type="datetime-local" x-model="row.deadline_at" :aria-label="'Срок подзадачи '+(i+1)"
                                class="min-w-0 border-0 bg-transparent p-0 text-right text-[13px] tabular-nums text-[#2A1F1A] focus:ring-0">
                        </label>
                    </template>
                    <button x-show="!timeOpen[row._key] && !row.deadline_at" type="button" class="flex min-h-11 items-center gap-2 text-[13px] text-[#777]"
                        @click="timeOpen[row._key]=true"><x-heroicon-o-clock class="size-4" /> Указать время</button>
                </div>
            </template>
            <button type="button" class="flex min-h-12 items-center gap-3 text-[16px] font-medium text-[#2A1F1A]"
                @click="rows.push({ _key: ++nextKey, title: '', deadline_at: '' }); $nextTick(() => $root.querySelectorAll('[data-subtask-title]')[rows.length - 1]?.focus())">
                <x-heroicon-o-plus-circle class="size-6 text-[#858585]" /> Добавить подзадачу
            </button>
            @error('subtasks.*')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
            @error('subtasks')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
        </div>
    </section>

    <details wire:ignore.self class="border-b border-dashed border-[#DDD] py-2" @if($errors->has('boardId') || $errors->has('columnId') || $errors->has('priority')) open @endif>
        <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 text-[16px] font-medium text-[#2A1F1A]">
            <span>Дополнительные параметры</span>
            <x-heroicon-o-chevron-down class="size-4 text-[#999]" />
        </summary>
        <div class="divide-y divide-[#EEEEEE] pb-2">
            <label class="flex min-h-12 items-center gap-3 text-[14px]">
                <span class="shrink-0 text-[#777]">Группа</span>
                <select wire:model.live="boardId" aria-label="Группа задачи" class="min-w-0 flex-1 border-0 bg-transparent text-right text-[14px] font-medium focus:ring-0">
                    <option value="">Разовые поручения</option>
                    @foreach($this->createBoards as $board)<option value="{{ $board->id }}">{{ $board->title }} @if($board->room) · {{ $board->room->title }} @endif</option>@endforeach
                </select>
            </label>
            @error('boardId')<p role="alert" class="py-1 text-xs text-[#C53B32]">{{ $message }}</p>@enderror
            <label class="flex min-h-12 items-center gap-3 text-[14px]">
                <span class="shrink-0 text-[#777]">Приоритет</span>
                <select wire:model="priority" class="min-w-0 flex-1 border-0 bg-transparent text-right text-[14px] font-medium focus:ring-0">
                    <option value="low">Низкий</option><option value="normal">Обычный</option><option value="high">Высокий</option><option value="urgent">Срочный</option>
                </select>
            </label>
            <label class="flex min-h-12 items-center gap-3 text-[14px]">
                <span class="shrink-0 text-[#777]">Колонка</span>
                <select wire:model="columnId" class="min-w-0 flex-1 border-0 bg-transparent text-right text-[14px] font-medium focus:ring-0">
                    <option value="">По умолчанию</option>
                    @foreach($this->columns as $column)<option value="{{ $column->id }}">{{ $column->title }}</option>@endforeach
                </select>
            </label>
        </div>
    </details>

    <x-mobile.page-action-bar class="tris-form-actions" :back="route('page-home')">
        <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" wire:target="createTask"><span wire:loading.remove wire:target="createTask">Создать задачу</span><span wire:loading wire:target="createTask">Создаём…</span></button>
    </x-mobile.page-action-bar>
</form>
        <x-mobile.bottom-sheet title="Тип задачи" ref="task-type" compact-typography wire:ignore.self data-sheet-native-scroll>
            <div class="divide-y divide-[#EEEEEE]">
                @if(\App\Models\TeaMeeting::manager(auth()->user()))
                    <a href="{{ route('tea.plan',['date'=>substr((string)$deadlineAt,0,10)]) }}" class="tris-mobile-press flex min-h-14 w-full items-center gap-3 text-left text-[15px] font-medium">
                        <x-controls.history-icon type="tea"/>Чаепитие
                    </a>
                @endif
                @foreach(Task::TYPES as $key => $label)
                    <button type="button" wire:key="task-type-{{ $key }}" x-on:click="$wire.$set('type', @js($key)); $el.closest('dialog').close()" aria-pressed="{{ $type === $key ? 'true' : 'false' }}" class="tris-mobile-press flex min-h-14 w-full items-center gap-3 text-left text-[15px] font-medium">
                        <x-mobile.task-icon :type="$key" class="size-6 shrink-0" /><span class="flex-1">{{ $label }}</span>
                        @if($type === $key)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                    </button>
                @endforeach
            </div>
        </x-mobile.bottom-sheet>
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
