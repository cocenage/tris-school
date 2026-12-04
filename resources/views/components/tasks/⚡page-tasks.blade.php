<?php

use App\Models\Task;
use App\Services\Apartments\ApartmentAccessService;
use App\Models\TaskBoard;
use App\Models\TaskBoardColumn;
use App\Models\User;
use App\Services\Tasks\DefaultTaskBoardService;
use App\Services\Tasks\TaskTelegramNotificationService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public ?int $boardFilterId = null;

    public function updatedBoardFilterId(): void
    {
        $this->resetPage();
    }

    public bool $createTaskOpen = false;

    public ?int $boardId = null;
    public ?int $columnId = null;

    public array $assigneeIds = [];

    public ?string $title = '';
    public ?string $description = '';
    public string $type = 'general';
    public ?int $apartmentId = null;
    public string $priority = 'normal';
    public ?string $deadlineAt = '';

    public function mount(DefaultTaskBoardService $defaultBoard): void
    {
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
        return Task::query()
            ->with(['room', 'board', 'column', 'assignees', 'assignee', 'checklistItems'])
            ->withCount([
                'comments',
                'checklistItems',
                'checklistItems as done_checklist_items_count' => fn ($query) => $query
                    ->where('is_done', true),
            ])
            ->visibleFor(Auth::user())
            ->whereNotIn('status', ['done', 'cancelled'])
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

        $this->createTaskOpen = true;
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
        $this->deadlineAt = '';
        $this->priority = 'normal';
        $this->type = 'general';
        $this->apartmentId = null;
        $this->assigneeIds = [];

        $this->resetValidation();
    }

    public function createTask(
        TaskTelegramNotificationService $telegram,
        DefaultTaskBoardService $defaultBoard,
    ): void {
        abort_unless($this->canCreateTasks, 403);

        $this->validate([
            'boardId' => ['nullable', 'exists:task_boards,id'],
            'columnId' => ['nullable', 'exists:task_board_columns,id'],
            'assigneeIds' => ['array'],
            'assigneeIds.*' => ['exists:users,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', 'in:'.implode(',', array_keys(Task::TYPES))],
            'apartmentId' => ['nullable', 'integer', 'exists:apartments,id'],
            'priority' => ['required', 'in:low,normal,high,urgent'],
            'deadlineAt' => ['nullable', 'date'],
        ], [
            'title.required' => 'Напиши название задачи.',
            'title.max' => 'Название слишком длинное.',
            'description.max' => 'Описание слишком длинное.',
        ]);

        if ($this->apartmentId !== null) {
            abort_unless(app(ApartmentAccessService::class)->visibleQuery(Auth::user())->whereKey($this->apartmentId)->exists(), 403);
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
            'priority' => $this->priority,
            'deadline_at' => $this->deadlineAt ?: null,
            'sort_order' => Task::query()
                ->where('task_board_column_id', $column->id)
                ->max('sort_order') + 10,
        ]);

        $task->assignees()->sync($this->assigneeIds);

        $telegram->notifyTaskAssignees(
            $task->load(['assignees', 'assignee', 'room', 'board', 'column'])
        );

        $this->title = '';
        $this->description = '';
        $this->deadlineAt = '';
        $this->priority = 'normal';
        $this->type = 'general';
        $this->apartmentId = null;
        $this->assigneeIds = [];
        $this->createTaskOpen = false;

        $this->redirectRoute('page-tasks.show', $task, navigate: true);
    }

    protected function baseActiveTasksQuery()
    {
        return Task::query()
            ->visibleFor(Auth::user())
            ->whereNotIn('status', ['done', 'cancelled']);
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
        <span class="hidden" aria-hidden="true"></span>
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
    @class(['flex h-full min-h-0 flex-col', 'bg-[#F5F5F5]' => $createTaskOpen && $this->canCreateTasks, 'bg-white' => !$createTaskOpen || !$this->canCreateTasks])
>
    @if($createTaskOpen && $this->canCreateTasks)
    <div class="tris-request-form min-h-0 flex-1 overflow-y-auto px-5 pt-[42px] pb-[calc(112px+env(safe-area-inset-bottom))] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
        <form wire:submit="createTask" class="mx-auto max-w-2xl space-y-6" x-data="{ peopleSearch: '' }">
            <x-mobile.page-header title="Новая задача" />

            @if($errors->any())
                <div role="alert" class="space-y-1 rounded-[20px] bg-[#FFF1F0] p-3 text-[13px] text-[#C53B32]">
                    @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                </div>
            @endif

            <section aria-label="Тип задачи" class="grid grid-cols-2 gap-2">
                @foreach(Task::TYPES as $key => $label)
                    <button type="button" wire:click="$set('type', '{{ $key }}')" aria-pressed="{{ $type === $key ? 'true' : 'false' }}" @class(['tris-mobile-press flex min-h-[76px] min-w-0 flex-col items-start justify-between gap-2 rounded-[22px] p-3 text-left text-[14px] font-medium leading-tight', 'bg-[#2A1F1A] text-white' => $type === $key, 'bg-white text-[#2A1F1A]' => $type !== $key])>
                        <x-mobile.task-icon :type="$key" class="size-6" />
                        <span class="break-words">{{ $label }}</span>
                    </button>
                @endforeach
            </section>

            <section class="space-y-3">
                <label for="task-title" class="block text-[19px] font-semibold tracking-[-0.03em]">Что сделать?</label>
                <div class="rounded-[24px] bg-white px-4 py-2">
                    <input id="task-title" type="text" wire:model="title" maxlength="255" placeholder="Название задачи" class="min-h-12 w-full border-0 bg-transparent p-0 text-[17px] font-medium placeholder:text-[#999] focus:ring-0" />
                    <div class="h-px bg-[#EEEEEE]"></div>
                    <textarea aria-label="Описание" wire:model="description" rows="3" maxlength="2000" placeholder="Подробности (необязательно)" class="w-full resize-none border-0 bg-transparent px-0 py-3 text-[15px] leading-6 placeholder:text-[#999] focus:ring-0"></textarea>
                </div>
                <div class="rounded-[22px] bg-white px-4 py-2">
                    <label for="task-apartment" class="block pt-2 text-[12px] text-[#777]">Квартира</label>
                    <select id="task-apartment" wire:model="apartmentId" class="min-h-11 w-full border-0 bg-transparent pl-0 pr-8 text-[15px] focus:ring-0">
                        <option value="">Не выбрана</option>
                        @foreach(app(ApartmentAccessService::class)->visibleQuery(auth()->user())->where('is_active', true)->orderBy('name')->get(['id', 'name']) as $apartment)
                            <option value="{{ $apartment->id }}">{{ $apartment->name }}</option>
                        @endforeach
                    </select>
                </div>
            </section>

            <section class="space-y-3">
                <div class="flex items-baseline justify-between"><h2 class="text-[19px] font-semibold tracking-[-0.03em]">Кому?</h2><span class="text-[13px] text-[#777]">{{ count($assigneeIds) ?: 'Не выбрано' }}</span></div>
                <div class="rounded-[24px] bg-white p-3">
                    <div class="flex items-center gap-2 rounded-full bg-[#F5F5F5] px-3">
                        <x-heroicon-o-magnifying-glass class="size-5 shrink-0 text-[#888]" />
                        <input type="search" x-model="peopleSearch" aria-label="Поиск исполнителей" placeholder="Найти сотрудника" class="min-h-11 min-w-0 flex-1 border-0 bg-transparent p-0 text-[15px] focus:ring-0" />
                    </div>
                    @if(count($assigneeIds))
                        <div class="flex flex-wrap gap-1.5 pt-3">
                            @foreach($this->members->whereIn('id', $assigneeIds) as $person)
                                <button type="button" wire:click="removeTaskAssignee({{ $person->id }})" class="inline-flex items-center gap-1 rounded-full bg-[#F0F0F0] px-3 py-2 text-[13px]"><span>{{ $person->name }}</span><x-heroicon-o-x-mark class="size-3.5" /></button>
                            @endforeach
                        </div>
                    @endif
                    <div class="mt-2 max-h-[220px] overflow-y-auto divide-y divide-[#EEEEEE]">
                        @forelse($this->members as $user)
                            <label wire:key="task-person-{{ $user->id }}" x-show="!peopleSearch.trim() || @js(mb_strtolower($user->name)).includes(peopleSearch.trim().toLowerCase())" class="flex min-h-14 cursor-pointer items-center gap-3 py-2">
                                <x-mobile.user-avatar :employee="$user" :show-status="false" />
                                <span class="min-w-0 flex-1 break-words text-[15px]">{{ $user->name }}</span>
                                <input type="checkbox" wire:model.live="assigneeIds" value="{{ $user->id }}" class="size-5 rounded-full border-[#CCCCCC] text-[#2A1F1A] focus:ring-[#2A1F1A]" />
                            </label>
                        @empty
                            <p class="py-3 text-[14px] text-[#777]">Нет доступных сотрудников.</p>
                        @endforelse
                    </div>
                </div>
            </section>

            <section class="space-y-3">
                <h2 class="text-[19px] font-semibold tracking-[-0.03em]">Когда?</h2>
                <div class="grid grid-cols-3 gap-2">
                    @foreach(['setDeadlineToday'=>'Сегодня','setDeadlineTomorrow'=>'Завтра','clearDeadline'=>'Без срока'] as $action => $label)
                        @php
                            $active = match($action) {
                                'setDeadlineToday' => $deadlineAt === now()->setTime(18, 0)->format('Y-m-d\TH:i'),
                                'setDeadlineTomorrow' => $deadlineAt === now()->addDay()->setTime(18, 0)->format('Y-m-d\TH:i'),
                                default => blank($deadlineAt),
                            };
                        @endphp
                        <button type="button" wire:click="{{ $action }}" aria-pressed="{{ $active ? 'true' : 'false' }}" @class(['min-h-12 rounded-full px-2 text-[14px] font-medium', 'bg-[#2A1F1A] text-white' => $active, 'bg-white' => !$active])>{{ $label }}</button>
                    @endforeach
                </div>
                <input type="datetime-local" aria-label="Дата и время" wire:model.live="deadlineAt" class="min-h-14 w-full min-w-0 rounded-[22px] border-0 bg-white px-4 text-[15px] focus:ring-0" />
            </section>

            <details class="rounded-[22px] bg-white p-4">
                <summary class="cursor-pointer text-[15px] font-medium">Дополнительно</summary>
                <div class="mt-3 space-y-3">
                    <label class="block text-[13px] text-[#777]">Приоритет
                        <select wire:model="priority" class="mt-1 min-h-12 w-full rounded-[16px] border-0 bg-[#F5F5F5] text-[15px] text-[#2A1F1A]">
                            <option value="low">Низкий</option><option value="normal">Обычный</option><option value="high">Высокий</option><option value="urgent">Срочный</option>
                        </select>
                    </label>
                    <label class="block text-[13px] text-[#777]">Доска
                        <select wire:model.live="boardId" class="mt-1 min-h-12 w-full rounded-[16px] border-0 bg-[#F5F5F5] text-[15px] text-[#2A1F1A]">
                            <option value="">Разовые поручения</option>
                            @foreach($this->createBoards as $board)<option value="{{ $board->id }}">{{ $board->title }} · {{ $board->room?->title }}</option>@endforeach
                        </select>
                    </label>
                    <label class="block text-[13px] text-[#777]">Колонка
                        <select wire:model="columnId" class="mt-1 min-h-12 w-full rounded-[16px] border-0 bg-[#F5F5F5] text-[15px] text-[#2A1F1A]">
                            <option value="">По умолчанию</option>
                            @foreach($this->columns as $column)<option value="{{ $column->id }}">{{ $column->title }}</option>@endforeach
                        </select>
                    </label>
                </div>
            </details>
            <x-mobile.page-action-bar>
                <button type="button" wire:click="closeCreateTask" class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></button>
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

        @if ($this->boards->isNotEmpty())
            <div class="mt-[22px] flex gap-[7px] overflow-x-auto no-scrollbar">
                <button
                    type="button"
                    wire:click="$set('boardFilterId', null)"
                    class="shrink-0 rounded-full px-[12px] py-[7px] text-[13px]"
                    style="background: {{ $boardFilterId === null ? '#111111' : '#F2F2F2' }}; color: {{ $boardFilterId === null ? '#FFFFFF' : '#111111' }};"
                >
                    Все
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

        <p class="line-clamp-4 text-[18px] font-semibold leading-[1.04] tracking-[-0.04em] text-[#111111]">
            {{ $task->title }}
        </p>
    </div>

    <div>
        <p class="mb-[9px] truncate text-[12px] leading-none text-black/45">
            {{ $task->board?->title ?? 'Разовая задача' }}
        </p>

        <div class="flex items-end justify-between gap-[8px]">
            <div class="flex min-w-0 -space-x-[8px]">
                @forelse ($task->assignees->take(3) as $assignee)
                    <div class="flex h-[30px] w-[30px] items-center justify-center rounded-full border-2 border-white bg-white/90 text-[11px] font-semibold text-[#111111]">
                        {{ mb_substr($assignee->name ?? '?', 0, 1) }}
                    </div>
                @empty
                    <span class="rounded-full bg-white/75 px-[8px] py-[5px] text-[10px] leading-none text-black/45">
                        без исполнителя
                    </span>
                @endforelse
            </div>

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
                        Здесь появятся задачи, которые назначены тебе или доступны в твоих досках.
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
