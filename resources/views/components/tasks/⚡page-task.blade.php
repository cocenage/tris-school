<?php

use App\Models\Task;
use App\Models\TaskBoardColumn;
use App\Models\TaskChecklistItem;
use App\Models\TaskComment;
use App\Services\Tasks\TaskTelegramNotificationService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public Task $task;

    public bool $editOpen = false;
    public bool $moveOpen = false;

  public ?string $title = '';
public ?string $description = '';
    public string $type = 'general';
    public string $priority = 'normal';
    public string $category = '';
    public string $deadlineAt = '';
    public ?string $plannedStart = null;
    public ?int $durationMinutes = null;

    public array $assigneeIds = [];

    public string $newComment = '';
    public string $newChecklistItem = '';

    public function mount(Task $task): void
    {
        $this->task = $task->load([
            'room.users',
            'board.columns',
            'column',
            'assignees',
            'assignee',
            'creator',
            'comments.user',
            'checklistItems',
        ]);

        abort_unless($this->canViewTask(), 403);

        $this->fillForm();
    }

    public function fillForm(): void
    {
        $this->title = $this->task->title;
        $this->description = $this->task->description ?? '';
        $this->type = $this->task->taskType();
        $this->priority = $this->task->priority;
        $this->category = $this->task->category ?? '';
        $this->deadlineAt = $this->task->deadline_at?->format($this->task->deadline_has_time === false ? 'Y-m-d' : 'Y-m-d\TH:i') ?? '';

        $this->plannedStart = $this->task->starts_at?->format('Y-m-d\\TH:i');
        $this->durationMinutes = $this->task->duration_minutes;

        $this->assigneeIds = $this->task->assignees->pluck('id')->toArray();

        if (empty($this->assigneeIds) && $this->task->assigned_to) {
            $this->assigneeIds = [$this->task->assigned_to];
        }
    }

    public function refreshTask(): void
    {
        $this->task->refresh()->load([
            'room.users',
            'board.columns',
            'column',
            'assignees',
            'assignee',
            'creator',
            'comments.user',
            'checklistItems',
        ]);
    }

    public function getMembersProperty()
    {
        return $this->task->room
            ?->users()
            ->orderBy('name')
            ->get() ?? collect();
    }

    public function getColumnsProperty()
    {
        return $this->task->board
            ?->columns()
            ->orderBy('sort_order')
            ->get() ?? collect();
    }

    public function assigneeNames(): string
    {
        if ($this->task->assignees->isNotEmpty()) {
            return $this->task->assignees->pluck('name')->join(', ');
        }

        return $this->task->assignee?->name ?? 'Не назначены';
    }

    public function save(TaskTelegramNotificationService $telegram): void
    {
        abort_unless($this->canManageTask(), 403);

        $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', 'in:'.implode(',', array_keys(Task::TYPES))],
            'priority' => ['required', 'in:low,normal,high,urgent'],
            'category' => ['nullable', 'string', 'max:60'],
            'assigneeIds' => ['array'],
            'assigneeIds.*' => ['exists:users,id'],
            'deadlineAt' => ['nullable', 'date'],
            'plannedStart' => ['nullable', 'date_format:Y-m-d\\TH:i'],
            'durationMinutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        if ($this->task->task_recurrence_id && $this->type !== 'general') {
            $this->addError('type', 'Повторяющаяся задача должна оставаться обычной.');
            return;
        }

        foreach ($this->assigneeIds as $userId) {
            abort_unless(
                $this->task->room->users()->where('users.id', $userId)->exists(),
                422
            );
        }

        // Apartment-linked cleaning assignments confer day-scoped access.
        // An assignee must not extend or delegate that authorization.
        if ($this->task->apartment_id && ($this->task->taskType() === 'cleaning' || $this->type === 'cleaning')) {
            $actor = Auth::user();
            abort_unless($actor?->isApproved() && $actor->canManageTasks(), 403);
            app(\App\Services\RolePreviewContext::class)->assertWritable();
            abort_unless(app(\App\Services\Apartments\ApartmentAccessService::class)
                ->visibleQuery($actor)->whereKey($this->task->apartment_id)->exists(), 403);
        }

        $deadline = $this->deadlineAt ? ($this->task->deadline_has_time === false ? $this->deadlineAt.' 23:59:59' : $this->deadlineAt) : null;
        $canPlan = in_array($this->task->taskType(), ['general', 'event'], true) && in_array($this->type, ['general', 'event'], true);
        if ($this->type === 'event' && (! $canPlan || blank($this->plannedStart))) {
            $this->addError('plannedStart', 'Укажи начало события.');
            return;
        }
        if ($canPlan && filled($this->plannedStart) && $deadline
            && \Carbon\CarbonImmutable::parse($this->plannedStart)->gt(\Carbon\CarbonImmutable::parse($deadline))) {
            $this->addError('plannedStart', 'Начало задачи должно быть до срока выполнения.');
            return;
        }

        $oldDeadline = $this->task->deadline_at?->format('Y-m-d H:i:s');
        $oldAssigneeIds = $this->task->assignees()->pluck('users.id')->sort()->values()->all();

        $this->task->update([
            'title' => $this->title,
            'description' => $this->description ?: null,
            'type' => $this->type,
            'priority' => $this->priority,
            'assigned_to' => $this->assigneeIds[0] ?? null,
            'deadline_at' => $deadline,
        ] + (trim($this->category) !== (string) $this->task->category ? ['category' => trim($this->category) ?: null] : []) + ($canPlan ? [
            'starts_at' => $this->plannedStart === $this->task->starts_at?->format('Y-m-d\\TH:i')
                ? $this->task->starts_at : ($this->plannedStart ?: null),
            'duration_minutes' => $this->durationMinutes,
        ] : []));

        $this->task->assignees()->sync($this->assigneeIds);

        $this->refreshTask();

        $newDeadline = $this->task->deadline_at?->format('Y-m-d H:i:s');
        $newAssigneeIds = $this->task->assignees()->pluck('users.id')->sort()->values()->all();

        if ($oldDeadline !== $newDeadline) {
            $telegram->notifyDeadlineChanged($this->task);
        }

        if ($oldAssigneeIds !== $newAssigneeIds) {
            $telegram->notifyTaskAssignees($this->task);
        }

        $this->editOpen = false;
    }

    public function moveToColumn(
        int $columnId,
        TaskTelegramNotificationService $telegram,
    ): void {
        abort_unless($this->canManageTask(), 403);

        $column = TaskBoardColumn::query()
            ->where('task_board_id', $this->task->task_board_id)
            ->findOrFail($columnId);

        $this->task->moveToColumn($column);

        $this->refreshTask();

        $telegram->notifyTaskMoved($this->task, $column->title);

        $this->moveOpen = false;
    }

    public function addChecklistItem(): void
    {
        abort_unless($this->canManageTask(), 403);

        $this->validate([
            'newChecklistItem' => ['required', 'string', 'max:255'],
        ]);

        TaskChecklistItem::create([
            'task_id' => $this->task->id,
            'title' => $this->newChecklistItem,
            'sort_order' => $this->task->checklistItems()->max('sort_order') + 10,
        ]);

        $this->newChecklistItem = '';

        $this->refreshTask();
    }

    public function toggleChecklistItem(int $itemId): void
    {
        abort_unless($this->canManageTask(), 403);

        $item = TaskChecklistItem::query()
            ->where('task_id', $this->task->id)
            ->findOrFail($itemId);

        $item->toggleDone(Auth::id());

        $this->refreshTask();
    }

    public function renameChecklistItem(int $itemId, string $title): void
    {
        abort_unless($this->canManageTask(), 403);
        $title = trim($title);
        validator(['subtask' => $title], ['subtask' => ['required', 'string', 'max:255']], [
            'subtask.required' => 'Укажи название подзадачи.',
        ])->validate();
        $this->task->checklistItems()->findOrFail($itemId)->update(['title' => $title]);
        $this->refreshTask();
    }

    public function updateChecklistItemDeadline(int $itemId, ?string $deadlineAt): void
    {
        abort_unless($this->canManageTask(), 403);
        validator(['deadlineAt' => $deadlineAt], ['deadlineAt' => ['nullable', 'date']])->validate();

        $this->task->checklistItems()->findOrFail($itemId)->update([
            'deadline_at' => filled($deadlineAt) ? $deadlineAt : null,
        ]);

        $this->refreshTask();
    }

    public function moveChecklistItem(int $itemId, int $direction): void
    {
        abort_unless($this->canManageTask(), 403);
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $this->task->checklistItems()->findOrFail($itemId)->moveBy($direction);
        $this->refreshTask();
    }

    public function deleteChecklistItem(int $itemId): void
    {
        abort_unless($this->canManageTask(), 403);

        TaskChecklistItem::query()
            ->where('task_id', $this->task->id)
            ->where('id', $itemId)
            ->delete();

        $this->refreshTask();
    }

    public function addComment(TaskTelegramNotificationService $telegram): void
    {
        $this->validate([
            'newComment' => ['required', 'string', 'max:2000'],
        ]);

        $comment = $this->newComment;

        TaskComment::create([
            'task_id' => $this->task->id,
            'user_id' => Auth::id(),
            'body' => $comment,
        ]);

        $this->newComment = '';

        $this->refreshTask();

        $telegram->notifyNewComment(
            $this->task,
            Auth::user(),
            $comment,
        );
    }

    public function markDone(): void
    {
        abort_unless($this->canManageTask(), 403);

        $this->task->markAsDone();

        $this->refreshTask();
    }

    public function stopRepeat(\App\Services\Tasks\TaskRecurrenceService $recurrences): void
    {
        abort_unless($this->canViewTask(), 403);
        $series = $this->task->recurrence()->firstOrFail();
        $recurrences->stop($series, Auth::user(), \Carbon\CarbonImmutable::now('Europe/Rome'));
        $this->refreshTask();
    }

    public function pageColor(): string
    {
        if ($this->task->status === 'overdue' || $this->task->isOverdue()) {
            return '#FFE1E1';
        }

        if ($this->task->priority === 'urgent') {
            return '#FFE8C7';
        }

        if ($this->task->status === 'done') {
            return '#E5F7EB';
        }

        if ($this->task->status === 'in_progress') {
            return '#E4F0FF';
        }

        return '#F6F6F6';
    }

    protected function canViewTask(): bool
    {
        $user = Auth::user();

        if ($this->isTaskAdmin($user)) {
            return true;
        }

        return $this->task->assigned_to === $user->id
            || $this->task->assignees()->where('users.id', $user->id)->exists()
            || $this->task->room?->users()->where('users.id', $user->id)->exists();
    }

    protected function canManageTask(): bool
    {
        if ($this->task->is_academy_onboarding) {
            return false;
        }
        $user = Auth::user();

        if ($this->isTaskAdmin($user)) {
            return true;
        }

        if ($this->task->assigned_to === $user->id) {
            return true;
        }

        if ($this->task->assignees()->where('users.id', $user->id)->exists()) {
            return true;
        }

        return $this->task->room?->users()
            ->where('users.id', $user->id)
            ->wherePivotIn('role', ['owner', 'manager'])
            ->exists() ?? false;
    }

    protected function isTaskAdmin($user): bool
    {
        if (method_exists($user, 'canManageTasks')) {
            return $user->canManageTasks();
        }

        return isset($user->role) && in_array($user->role, ['admin', 'supervisor'], true);
    }
};
?>

<x-slot:header>
    <div class="flex h-[73px] w-full items-center justify-between px-[15px]">
        <button
            type="button"
            onclick="history.back()"
            class="flex h-[40px] min-w-[40px] items-center justify-center rounded-full bg-[#E9E9E9]"
        >
            <x-heroicon-o-arrow-left class="h-[20px] w-[20px] stroke-[2.4]" />
        </button>

        <span class="text-[18px] leading-none">Задача</span>

        @unless($task->is_academy_onboarding)
        <button
            type="button"
            wire:click="$set('editOpen', true)"
            class="flex h-[40px] min-w-[40px] items-center justify-center rounded-full bg-[#111111] text-white"
        >
            <x-heroicon-o-pencil class="h-[18px] w-[18px] stroke-[2.4]" />
        </button>
        @else
            <span class="size-10" aria-hidden="true"></span>
        @endunless
    </div>
</x-slot:header>

<div class="h-full w-full overflow-hidden">
    <div class="h-full overflow-y-auto rounded-t-[40px] bg-white px-[15px] pt-[18px] pb-[120px]">

        <div class="rounded-[34px] p-[18px]" style="background: {{ $this->pageColor() }};">
            <div class="mb-[12px] flex flex-wrap gap-[6px]">
                <span class="rounded-full bg-white/70 px-[10px] py-[6px] text-[12px] leading-none">
                    {{ $task->column?->title ?? $task->displayStatus() }}
                </span>

                <span class="rounded-full bg-white/70 px-[10px] py-[6px] text-[12px] leading-none">
                    {{ $task->displayPriority() }}
                </span>

                @if ($task->deadline_at)
                    <span class="rounded-full bg-white/70 px-[10px] py-[6px] text-[12px] leading-none">
                        {{ $task->deadline_at->format($task->deadline_has_time === false ? 'd.m' : 'd.m H:i') }}
                    </span>
                @endif
            </div>

            @if($task->category || $task->taskType() === 'event')
                <p class="mb-2 text-[13px] text-black/60">{{ collect([$task->taskType() === 'event' ? $task->typeLabel() : null, $task->category])->filter()->join(' · ') }}</p>
            @endif
            <h1 class="text-[28px] font-semibold leading-[1.05]">
                {{ $task->title }}
            </h1>

            @if ($task->task_recurrence_id && ($series = $task->recurrence))
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-[13px]">
                    <span class="text-black/60">{{ \App\Services\Tasks\TaskRecurrenceService::RULES[$series->rule] ?? 'Повтор' }}{{ $series->stopped_at ? ' · остановлен' : '' }}</span>
                    @if(!$series->stopped_at && app(\App\Services\Tasks\TaskRecurrenceService::class)->canStop($series, Auth::user()))
                        <button type="button" wire:click="stopRepeat" wire:confirm="Остановить все будущие повторы? Сегодняшняя задача и история сохранятся." class="min-h-11 rounded-full bg-white/70 px-4 font-medium">Остановить повтор</button>
                    @endif
                </div>
            @endif

            @if($task->reminder_at)
                <p class="mt-2 flex items-center gap-2 text-[13px] text-black/60"><x-heroicon-o-bell class="size-4" />{{ $task->reminder_at->format('d.m H:i') }}</p>
            @endif

            @if ($task->description)
                <p class="mt-[14px] text-[15px] leading-[1.35] text-black/70">
                    {{ $task->description }}
                </p>
            @endif

            @if($task->is_academy_onboarding && (int) $task->assigned_to === (int) Auth::id())
                <a href="{{ route('page-home') }}" onclick="try { sessionStorage.setItem(@js('tris.guide.manual.'.auth()->id()), String(Date.now())); } catch {}" class="mt-4 flex min-h-12 items-center justify-between gap-3 rounded-[20px] bg-white px-4 py-3 text-[15px] font-semibold">
                    <span>Перейти к обучению</span>
                    <x-heroicon-o-chevron-right class="size-5 shrink-0" />
                </a>
            @endif

            <div class="mt-[16px] grid grid-cols-2 gap-[8px]">
                <div class="rounded-[22px] bg-white/70 p-[12px]">
                    <p class="text-[12px] text-black/40">Исполнители</p>
                    <p class="mt-[5px] line-clamp-2 text-[14px] leading-[1.2]">
                        {{ $this->assigneeNames() }}
                    </p>
                </div>

                <div class="rounded-[22px] bg-white/70 p-[12px]">
                    <p class="text-[12px] text-black/40">Доска</p>
                    <p class="mt-[5px] truncate text-[14px] leading-none">
                        {{ $task->board?->title ?? 'Без доски' }}
                    </p>
                </div>
            </div>

            @unless($task->is_academy_onboarding)
            <div class="mt-[12px] flex flex-wrap gap-[8px]">
                <button
                    type="button"
                    wire:click="$set('moveOpen', true)"
                    class="h-[42px] rounded-full bg-white px-[15px] text-[14px]"
                >
                    Переместить
                </button>

                @if ($task->status !== 'done')
                    <button
                        type="button"
                        wire:click="markDone"
                        class="h-[42px] rounded-full bg-[#111111] px-[15px] text-[14px] text-white"
                    >
                        {{ $task->is_academy_onboarding ? 'Завершить обучение' : 'Готово' }}
                    </button>
                @endif
            </div>
            @endunless
        </div>

        <section class="mt-[14px] rounded-[30px] bg-[#F6F6F6] p-[15px]">
            @php($manageable = $this->canManageTask())
            <p class="mb-3 text-[21px] font-semibold leading-none">Подзадачи</p>
            @foreach ($task->checklistItems as $item)
                <div wire:key="subtask-{{ $item->id }}" class="mb-2 rounded-[20px] bg-white px-3 py-1">
                    <div class="flex items-center gap-3">
                        <input type="checkbox" class="size-5 shrink-0" aria-label="{{ $item->title }}" @checked($item->is_done)
                            @disabled(!$manageable) wire:click="toggleChecklistItem({{ $item->id }})" wire:loading.attr="disabled">
                        @if ($manageable)
                            <input type="text" value="{{ $item->title }}" maxlength="255" aria-label="Название подзадачи"
                                class="min-h-11 min-w-0 flex-1 border-0 p-0 text-[16px] {{ $item->is_done ? 'line-through text-black/50' : '' }}"
                                @keydown.enter.prevent="$el.blur()" @change="$wire.renameChecklistItem({{ $item->id }}, $el.value)">
                        @else
                            <span class="break-words">{{ $item->title }}</span>
                        @endif
                    </div>
                    @if ($manageable)
                        <label class="flex min-h-9 items-center justify-between gap-3 border-t border-[#F0F0F0] pl-8 text-[12px]">
                            <span class="text-[#777]">Срок подзадачи</span>
                            <input type="datetime-local" aria-label="Срок подзадачи: {{ $item->title }}"
                                value="{{ $item->deadline_at?->copy()->setTimezone('Europe/Rome')->format('Y-m-d\\TH:i') }}"
                                wire:change="updateChecklistItemDeadline({{ $item->id }}, $event.target.value)"
                                class="min-w-0 border-0 bg-transparent p-0 text-right text-[13px] tabular-nums text-[#2A1F1A] focus:ring-0">
                        </label>
                        <div class="flex gap-4 pl-8 text-[13px]">
                            @unless ($loop->first)<button type="button" class="min-h-10" wire:click="moveChecklistItem({{ $item->id }}, -1)">Выше</button>@endunless
                            @unless ($loop->last)<button type="button" class="min-h-10" wire:click="moveChecklistItem({{ $item->id }}, 1)">Ниже</button>@endunless
                            <button type="button" class="ml-auto min-h-10 text-[#C53B32]" wire:click="deleteChecklistItem({{ $item->id }})">Удалить</button>
                        </div>
                    @elseif ($item->deadline_at)
                        <time class="block pb-2 pl-8 text-[12px] text-[#777]">{{ $item->deadline_at->copy()->setTimezone('Europe/Rome')->format('d.m · H:i') }}</time>
                    @endif
                </div>
            @endforeach
            @error('subtask')<p class="text-sm text-[#C53B32]" role="alert">{{ $message }}</p>@enderror
            @if ($manageable)
                <div class="flex items-center gap-2">
                    <input type="text" wire:model="newChecklistItem" maxlength="255" wire:keydown.enter.prevent="addChecklistItem"
                        placeholder="Новая подзадача" class="h-11 min-w-0 flex-1 rounded-full border-0 bg-white px-3 text-[16px]">
                    <button type="button" class="min-h-11 text-sm" wire:click="addChecklistItem">Добавить</button>
                </div>
                @error('newChecklistItem')<p role="alert" class="text-sm text-[#C53B32]">{{ $message }}</p>@enderror
            @endif
        </section>

        <section class="mt-[14px] rounded-[30px] bg-[#F6F6F6] p-[15px]">
            <p class="mb-[7px] text-[21px] font-semibold leading-none">
                Обсуждение
            </p>

            <p class="mb-[12px] text-[13px] leading-[1.25] text-black/40">
                Все вопросы по задаче лучше писать здесь, чтобы история не терялась в Telegram.
            </p>

            <div class="space-y-[8px]">
                @forelse ($task->comments as $comment)
                    <div class="rounded-[22px] bg-white p-[12px]">
                        <div class="mb-[7px] flex items-center justify-between gap-[10px]">
                            <p class="truncate text-[13px] font-medium leading-none">
                                {{ $comment->user?->name ?? 'Пользователь' }}
                            </p>

                            <p class="shrink-0 text-[11px] text-black/30">
                                {{ $comment->created_at->format('d.m H:i') }}
                            </p>
                        </div>

                        <p class="text-[14px] leading-[1.35] text-black/75">
                            {{ $comment->body }}
                        </p>
                    </div>
                @empty
                    <p class="rounded-[22px] bg-white p-[12px] text-[14px] text-black/40">
                        Комментариев пока нет
                    </p>
                @endforelse
            </div>

            <div class="mt-[10px] space-y-[8px]">
                <textarea
                    wire:model="newComment"
                    placeholder="Написать комментарий"
                    rows="3"
                    class="w-full rounded-[22px] bg-white px-[14px] py-[12px] text-[14px]"
                ></textarea>

                <x-ui.button wire:click="addComment">
                    Отправить
                </x-ui.button>
            </div>
        </section>
    </div>

    <x-ui.bottom-sheet model="moveOpen">
        <div class="p-[20px]">
            <p class="text-[24px] font-semibold leading-none">
                Переместить
            </p>

            <div class="mt-[16px] space-y-[8px]">
                @foreach ($this->columns as $column)
                    <button
                        type="button"
                        wire:click="moveToColumn({{ $column->id }})"
                        class="flex h-[54px] w-full items-center justify-between rounded-[22px] bg-[#F6F6F6] px-[15px] text-left"
                    >
                        <span>{{ $column->title }}</span>

                        @if ($task->task_board_column_id === $column->id)
                            <span class="text-[13px] text-black/35">сейчас</span>
                        @endif
                    </button>
                @endforeach
            </div>
        </div>
    </x-ui.bottom-sheet>

    <x-ui.bottom-sheet model="editOpen">
        <div class="p-[20px]">
            <p class="text-[24px] font-semibold leading-none">
                Редактировать
            </p>

            <div class="mt-[16px] space-y-[10px]">
            <div class="space-y-2">
                <p class="text-[13px] font-medium text-[#777777]">Тип задачи</p>
                <div class="grid grid-cols-2 gap-[6px]">
                    @foreach(Task::TYPES as $key => $label)
                        @continue($key === 'event' && ! in_array($task->taskType(), ['general', 'event'], true))
                        <button type="button" wire:click="$set('type', '{{ $key }}')" aria-pressed="{{ $type === $key ? 'true' : 'false' }}" @class(['tris-mobile-press flex min-h-12 min-w-0 items-center gap-2 rounded-[18px] px-3 py-2 text-left text-[13px] leading-tight font-medium', 'bg-[#2A1F1A] text-white' => $type === $key, 'bg-[#EAEAEA] text-[#666666]' => $type !== $key])>
                            <x-mobile.task-icon :type="$key" class="size-5" />
                            <span class="min-w-0 break-words">{{ $label }}</span>
                        </button>
                    @endforeach
                </div>
                @error('type')<p class="text-[12px] text-red-500">{{ $message }}</p>@enderror
            </div>
                <input
                    type="text"
                    wire:model="title"
                    placeholder="Название"
                    class="h-[50px] w-full rounded-[20px] bg-[#F6F6F6] px-[14px]"
                >

                <textarea
                    wire:model="description"
                    placeholder="Описание"
                    rows="3"
                    class="w-full rounded-[20px] bg-[#F6F6F6] px-[14px] py-[12px]"
                ></textarea>

                <label class="block text-[13px] text-[#777]">Категория
                    <input wire:model="category" maxlength="60" placeholder="Без категории" class="mt-1 h-[50px] w-full rounded-[20px] bg-[#F6F6F6] px-[14px] text-[16px]">
                </label>

                <div class="rounded-[22px] bg-[#F6F6F6] p-[12px]">
                    <div class="mb-[10px]">
                        <p class="text-[13px] font-medium leading-none">
                            Исполнители
                        </p>

                        <p class="mt-[5px] text-[12px] leading-[1.2] text-black/40">
                            Тут отображаются только участники пространства
                        </p>
                    </div>

                    <div class="max-h-[190px] space-y-[6px] overflow-y-auto">
                        @foreach ($this->members as $user)
                            <label class="flex items-center gap-[10px] rounded-[18px] bg-white px-[12px] py-[10px]">
                                <input
                                    type="checkbox"
                                    wire:model="assigneeIds"
                                    value="{{ $user->id }}"
                                    class="h-[17px] w-[17px]"
                                >

                                <span class="text-[14px]">
                                    {{ $user->name }}
                                </span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-[8px]">
                    <select wire:model="priority" class="h-[50px] w-full rounded-[20px] bg-[#F6F6F6] px-[14px]">
                        <option value="low">Низкий</option>
                        <option value="normal">Обычный</option>
                        <option value="high">Высокий</option>
                        <option value="urgent">Срочный</option>
                    </select>

                    <input
                        type="{{ $task->deadline_has_time === false ? 'date' : 'datetime-local' }}"
                        wire:model="deadlineAt"
                        class="h-[50px] w-full rounded-[20px] bg-[#F6F6F6] px-[10px] text-[13px]"
                    >
                </div>

                @if(in_array($task->taskType(), ['general', 'event'], true) && in_array($type, ['general', 'event'], true))
                    <label class="block text-[13px] text-[#777]">Начало
                        <input type="datetime-local" wire:model="plannedStart" class="mt-1 h-[50px] w-full rounded-[20px] bg-[#F6F6F6] px-[14px] text-[16px]">
                    </label>
                    @error('plannedStart')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
                    <label class="block text-[13px] text-[#777]">Длительность, минуты
                        <input type="number" min="1" max="1440" wire:model="durationMinutes" placeholder="Не указана" class="mt-1 h-[50px] w-full rounded-[20px] bg-[#F6F6F6] px-[14px] text-[16px]">
                    </label>
                    @error('durationMinutes')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
                @endif
                <x-ui.button wire:click="save">
                    Сохранить
                </x-ui.button>
            </div>
        </div>
    </x-ui.bottom-sheet>
</div>
