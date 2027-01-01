<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Task extends Model
{
    public const TYPES = [
        'general' => 'Обычная задача',
        'event' => 'Событие',
        'cleaning' => 'Уборка',
        'control' => 'Контроль',
        'coaching' => 'Коучинг',
        'antigoccia' => 'Антикапля',
        'inventory' => 'Доставка инвентаря',
    ];

    protected $attributes = ['type' => 'general'];

    protected $fillable = [
        'type',
        'apartment_id',
        'subject_employee_id',
        'task_room_id',
        'task_board_id',
        'task_board_column_id',
        'created_by',
        'assigned_to',
        'title',
        'description',
        'status',
        'priority',
        'category',
        'reminder_policy',
        'reminder_at',
        'reminder_processed_at',
        'sort_order',
        'starts_at',
        'duration_minutes',
        'task_recurrence_id',
        'occurs_on',
        'deadline_at',
        'deadline_has_time',
        'completed_at',
        'cancelled_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'duration_minutes' => 'integer',
        'occurs_on' => 'immutable_date',
        'deadline_at' => 'datetime',
        'reminder_at' => 'datetime',
        'reminder_processed_at' => 'datetime',
        'deadline_has_time' => 'boolean',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function recurrence(): BelongsTo
    {
        return $this->belongsTo(TaskRecurrence::class, 'task_recurrence_id');
    }

    public function deadlineLabel(): ?string
    {
        return $this->deadline_at?->format($this->deadline_has_time === false ? 'd.m.Y' : 'd.m.Y H:i');
    }

    protected static function booted(): void
    {
        static::saving(function (self $task): void {
            if ($task->reminder_policy === 'auto') {
                $task->reminder_at = $task->starts_at
                    ?? ($task->deadline_has_time !== false ? $task->deadline_at : null);
            } elseif ($task->reminder_policy === 'none') {
                $task->reminder_at = null;
            }

            if ($task->isDirty('reminder_at')) {
                $task->reminder_processed_at = null;
            }
        });
        static::updating(function (self $task): void {
            abort_if((bool) $task->getOriginal('is_academy_onboarding'), 403, 'Обучение завершается только после прохождения курса.');
        });
        static::deleting(function (self $task): void {
            abort_if((bool) $task->is_academy_onboarding, 403, 'Системную задачу обучения нельзя удалить вручную.');
        });
    }

    public function taskType(): string
    {
        return array_key_exists($this->type ?? '', self::TYPES) ? $this->type : 'general';
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->taskType()];
    }

    /** The caller supplies only apartment data already visible to the viewer. */
    public function plannerTitle(?Apartment $visibleApartment = null, ?string $catalogName = null): string
    {
        if (! in_array($this->taskType(), ['cleaning', 'control'], true) || ! $this->apartment_id) {
            return (string) $this->title;
        }

        $label = $visibleApartment && (int) $visibleApartment->id === (int) $this->apartment_id
            ? $visibleApartment->workLabel() : '';
        $catalogName = trim((string) $catalogName);

        return $label !== '' ? $label : ($catalogName !== '' ? $catalogName : (string) $this->title);
    }

    public function apartment(): BelongsTo
    {
        return $this->belongsTo(Apartment::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(TaskRoom::class, 'task_room_id');
    }

    public function board(): BelongsTo
    {
        return $this->belongsTo(TaskBoard::class, 'task_board_id');
    }

    public function column(): BelongsTo
    {
        return $this->belongsTo(TaskBoardColumn::class, 'task_board_column_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_assignees')
            ->withTimestamps();
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TaskComment::class)
            ->latest();
    }

    public function checklistItems(): HasMany
    {
        return $this->hasMany(TaskChecklistItem::class)
            ->orderBy('sort_order');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(TaskNotification::class);
    }

    public function scopeAssignedTo(Builder $query, User|int $user): Builder
    {
        $id = $user instanceof User ? $user->id : $user;

        return $query->where(function (Builder $query) use ($id): void {
            $query->where('assigned_to', $id)
                ->orWhereHas('assignees', fn (Builder $assignees) => $assignees->where('users.id', $id));
        });
    }

    public function scopeVisibleFor(Builder $query, User $user): Builder
    {
        if (method_exists($user, 'canManageTasks') && $user->canManageTasks()) {
            return $query;
        }

        if (isset($user->role) && in_array($user->role, ['admin', 'supervisor'], true)) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($user) {
            $query
                ->where('assigned_to', $user->id)
                ->orWhereHas('assignees', function (Builder $query) use ($user) {
                    $query->where('users.id', $user->id);
                })
                ->orWhereHas('room.users', function (Builder $query) use ($user) {
                    $query->where('users.id', $user->id);
                });
        });
    }

    public function scopeNotClosed(Builder $query): Builder
    {
        return $query->whereNotIn('status', ['done', 'cancelled']);
    }

    public function isDone(): bool
    {
        return $this->status === 'done';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isOverdue(): bool
    {
        return $this->deadline_at
            && ! $this->isDone()
            && ! $this->isCancelled()
            && $this->deadline_at->isPast();
    }

    public function displayStatus(): string
    {
        return match ($this->status) {
            'new' => 'Новая',
            'in_progress' => 'В работе',
            'review' => 'Проверка',
            'done' => 'Готово',
            'overdue' => 'Просрочена',
            'cancelled' => 'Отменена',
            default => 'Задача',
        };
    }

    public function displayPriority(): string
    {
        return match ($this->priority) {
            'low' => 'Низкий',
            'normal' => 'Обычный',
            'high' => 'Высокий',
            'urgent' => 'Срочный',
            default => 'Обычный',
        };
    }

    public function checklistProgress(): string
    {
        $items = $this->relationLoaded('checklistItems')
            ? $this->checklistItems
            : $this->checklistItems()->get();

        $total = $items->count();

        if ($total === 0) {
            return '0/0';
        }

        $done = $items->where('is_done', true)->count();

        return "{$done}/{$total}";
    }

    public function markAsDone(): void
    {
        $this->authorizeCleaningReactivation();
        $doneColumn = $this->board?->columns()
            ->where('is_done_column', true)
            ->first();

        $this->update([
            'status' => 'done',
            'task_board_column_id' => $doneColumn?->id ?? $this->task_board_column_id,
            'completed_at' => now(),
            'cancelled_at' => null,
        ]);
    }

    public function markAsOverdue(): void
    {
        if ($this->isDone() || $this->isCancelled()) {
            return;
        }

        $this->update([
            'status' => 'overdue',
        ]);
    }

    public function moveToColumn(TaskBoardColumn $column): void
    {
        $this->authorizeCleaningReactivation();
        $status = match ($column->slug) {
            'new' => 'new',
            'in_progress' => 'in_progress',
            'review' => 'review',
            'done' => 'done',
            default => $this->status,
        };

        $this->update([
            'task_board_column_id' => $column->id,
            'status' => $status,
            'completed_at' => $column->is_done_column ? now() : null,
            'cancelled_at' => null,
        ]);
    }

    private function authorizeCleaningReactivation(): void
    {
        if (! $this->isCancelled() || $this->taskType() !== 'cleaning' || ! $this->apartment_id) {
            return;
        }

        $actor = auth()->user();
        if ($actor === null) {
            return; // Trusted CLI and background services.
        }

        abort_unless($actor->isApproved() && $actor->canManageTasks(), 403);
        app(\App\Services\RolePreviewContext::class)->assertWritable();
        abort_unless(app(\App\Services\Apartments\ApartmentAccessService::class)
            ->visibleQuery($actor)->whereKey($this->apartment_id)->exists(), 403);
    }

    public function assigneeNames(): string
    {
        $this->loadMissing(['assignees', 'assignee']);

        if ($this->assignees->isNotEmpty()) {
            return $this->assignees->pluck('name')->join(', ');
        }

        return $this->assignee?->name ?? 'Без исполнителя';
    }
}
