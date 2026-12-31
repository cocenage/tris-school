<?php

namespace App\Services\Calendar;

use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Models\ShiftPlan;
use App\Services\Tasks\ShiftPlanWork;
use Illuminate\Support\Facades\Schema;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class TaskCalendarEventService
{
    public function getEvents(User $user, Carbon $rangeStart, Carbon $rangeEnd): Collection
    {
        // Shift work belongs to personal planners, not the shared calendar.
        $shiftTaskIds = Schema::hasTable('shift_plans')
            ? ShiftPlan::query()->get(['tasks'])->flatMap(fn (ShiftPlan $plan) => collect(array_merge(ShiftPlanWork::rows($plan), ShiftPlanWork::rows($plan, ShiftPlanWork::ACTIVITY_SOURCE)))->pluck('task_id'))
                ->filter()->unique()->values()->all()
            : [];

        $range = [$rangeStart->copy()->startOfDay(), $rangeEnd->copy()->endOfDay()];
        $tasks = Task::query()
            ->when($shiftTaskIds !== [], fn ($query) => $query->whereIntegerNotInRaw('id', $shiftTaskIds))
            ->with(['room', 'board', 'column', 'assignees', 'assignee'])
            ->visibleFor($user)
            ->where(fn ($query) => $query->whereBetween('deadline_at', $range)
                ->orWhere(fn ($planned) => $planned->where('type', 'general')->whereBetween('starts_at', $range)))
            ->where('status', '!=', 'cancelled')
            ->get()
            ->flatMap(function (Task $task) use ($range): array {
                $rows = [];
                if ($task->deadline_at?->betweenIncluded(...$range)) {
                    $rows[] = $this->mapTask($task);
                }
                if ($task->taskType() === 'general' && $task->starts_at?->betweenIncluded(...$range)
                    && (! $task->deadline_at || ! $task->starts_at->isSameDay($task->deadline_at))) {
                    $rows[] = $this->mapTask($task, $task->starts_at);
                }

                return $rows;
            })->values();

        if (! Schema::hasTable('task_checklist_items') || ! Schema::hasColumn('task_checklist_items', 'deadline_at')) {
            return $tasks;
        }

        $subtasks = TaskChecklistItem::query()
            ->with(['task.room', 'task.board', 'task.column', 'task.assignees', 'task.assignee'])
            ->whereNotNull('deadline_at')
            ->whereBetween('deadline_at', [
                $rangeStart->copy()->startOfDay(),
                $rangeEnd->copy()->endOfDay(),
            ])
            ->whereHas('task', fn ($query) => $query
                ->visibleFor($user)
                ->where('status', '!=', 'cancelled')
                ->when($shiftTaskIds !== [], fn ($query) => $query->whereIntegerNotInRaw('tasks.id', $shiftTaskIds)))
            ->get()
            ->map(fn (TaskChecklistItem $item) => $this->mapSubtask($item));

        return $tasks->concat($subtasks)->values();
    }

    protected function mapSubtask(TaskChecklistItem $item): array
    {
        $task = $item->task;
        $deadline = $item->deadline_at->copy();

        return [
            'id' => 'task_subtask_' . $item->id,
            'title' => '↳ ' . $item->title,
            'description' => collect([$task->title, $task->assigneeNames(), $deadline->format('H:i')])->filter()->join(' · '),
            'short' => mb_strimwidth('↳ ' . $item->title, 0, 18, '...'),
            'type' => 'tasks',
            'priority' => $item->is_done ? 40 : $this->calendarPriority($task),
            'start' => $deadline->copy()->startOfDay(),
            'end' => $deadline->copy()->startOfDay(),
            'style' => $item->is_done ? 'background:#E5F7EB;color:#111111;' : $this->taskStyle($task),
            'source' => 'task',
            'source_id' => $task->id,
            'url' => route('page-tasks.show', $task),
            'meta' => [
                'room' => $task->room?->title,
                'board' => $task->board?->title,
                'column' => $task->column?->title,
                'assignees' => $task->assigneeNames(),
                'status' => $item->is_done ? 'done' : $task->status,
                'status_label' => $item->is_done ? 'Выполнена' : $task->displayStatus(),
                'priority' => $task->priority,
                'priority_label' => $task->displayPriority(),
                'deadline_time' => $deadline->format('H:i'),
                'subtask_id' => $item->id,
                'parent_title' => $task->title,
            ],
        ];
    }

    protected function mapTask(Task $task, ?Carbon $planned = null): array
    {
        $day = ($planned ?? $task->deadline_at)->copy();
        $startTime = $planned ?? ($task->taskType() === 'general' && $task->starts_at?->isSameDay($day) ? $task->starts_at : null);

        return [
            'id' => ($planned && $task->deadline_at ? 'task_start_' : 'task_') . $task->id,
            'title' => $task->title,
            'description' => $planned ? collect([$task->assigneeNames(), 'Начало '.$planned->format('H:i')])->filter()->join(' · ') : $this->description($task),
            'short' => $this->shortTitle($task),
            'type' => 'tasks',
            'priority' => $this->calendarPriority($task),
            'start' => $day->copy()->startOfDay(),
            'end' => $day->copy()->startOfDay(),
            'style' => $this->taskStyle($task),

            'source' => 'task',
            'source_id' => $task->id,
            'url' => route('page-tasks.show', $task),

            'meta' => [
                'room' => $task->room?->title,
                'board' => $task->board?->title,
                'column' => $task->column?->title,
                'assignees' => $task->assigneeNames(),
                'status' => $task->status,
                'status_label' => $task->displayStatus(),
                'priority' => $task->priority,
                'priority_label' => $task->displayPriority(),
                'deadline_time' => $task->deadline_has_time === false ? null : $task->deadline_at?->format('H:i'),
                'display_time' => $startTime?->format('H:i') ?? ($task->deadline_has_time === false ? null : $task->deadline_at?->format('H:i')),
                'duration_minutes' => $task->duration_minutes,
            ],
        ];
    }

    protected function description(Task $task): string
    {
        return collect([
            $task->room?->title,
            $task->board?->title,
            $task->assigneeNames(),
            $task->deadline_has_time === false ? null : $task->deadline_at?->format('H:i'),
        ])->filter()->join(' · ');
    }

    protected function shortTitle(Task $task): string
    {
        $emoji = match (true) {
            $task->status === 'overdue' || $task->isOverdue() => '🔥',
            $task->priority === 'urgent' => '⚡',
            $task->status === 'done' => '✓',
            default => '📝',
        };

        return mb_strimwidth($emoji . ' ' . $task->title, 0, 18, '...');
    }

    protected function calendarPriority(Task $task): int
    {
        if ($task->status === 'overdue' || $task->isOverdue()) {
            return 160;
        }

        if ($task->priority === 'urgent') {
            return 150;
        }

        if ($task->priority === 'high') {
            return 140;
        }

        if ($task->status === 'done') {
            return 40;
        }

        return 120;
    }

    protected function taskStyle(Task $task): string
    {
        if ($task->status === 'overdue' || $task->isOverdue()) {
            return 'background:#FFE1E1;color:#111111;';
        }

        if ($task->priority === 'urgent') {
            return 'background:#FFE8C7;color:#111111;';
        }

        return match ($task->status) {
            'new' => 'background:#F6F6F6;color:#111111;',
            'in_progress' => 'background:#E4F0FF;color:#111111;',
            'review' => 'background:#FFEBC2;color:#111111;',
            'done' => 'background:#E5F7EB;color:#111111;',
            default => 'background:#F6F6F6;color:#111111;',
        };
    }
}
