<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\TaskRecurrence;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TaskRecurrenceService
{
    public const RULES = ['daily' => 'Каждый день', 'weekdays' => 'По будням', 'weekly' => 'Раз в неделю', 'custom' => 'По дням недели'];

    public static function matches(string $rule, array $weekdays, CarbonImmutable $anchor, CarbonImmutable $day): bool
    {
        if ($day->lt($anchor)) {
            return false;
        }

        return match ($rule) {
            'daily' => true,
            'weekdays' => $day->dayOfWeekIso <= 5,
            'weekly' => $day->dayOfWeekIso === $anchor->dayOfWeekIso,
            'custom' => in_array($day->dayOfWeekIso, array_map('intval', $weekdays), true),
            default => false,
        };
    }

    /** The initial task is already persisted in the caller's transaction. */
    public function start(Task $task, string $rule, array $weekdays, CarbonImmutable $now): TaskRecurrence
    {
        abort_unless($task->taskType() === 'general' && isset(self::RULES[$rule]) && ! $task->task_recurrence_id, 422);
        abort_if($rule === 'custom' && $weekdays === [], 422);
        abort_unless($task->starts_at || $task->deadline_at, 422);

        $anchor = CarbonImmutable::parse(($task->starts_at ?? $task->deadline_at ?? $now)->toDateString(), 'Europe/Rome');
        abort_unless(self::matches($rule, $weekdays, $anchor, $anchor), 422);
        $template = $task->only([
            'task_room_id', 'task_board_id', 'task_board_column_id', 'created_by', 'title', 'description',
            'type', 'priority', 'starts_at', 'deadline_at', 'deadline_has_time', 'duration_minutes',
            'category', 'reminder_policy',
        ]);
        // Store local wall-clock values rather than JSON UTC timestamps to preserve hours across DST.
        $template['starts_at'] = $task->starts_at?->format('Y-m-d H:i:s');
        $template['deadline_at'] = $task->deadline_at?->format('Y-m-d H:i:s');
        $template['reminder_at'] = $task->reminder_at?->format('Y-m-d H:i:s');
        $template['assignee_ids'] = $task->assignees()->pluck('users.id')->all();
        if ($task->assigned_to) {
            $template['assignee_ids'] = array_values(array_unique([$task->assigned_to, ...$template['assignee_ids']]));
        }
        $template['subtasks'] = $task->checklistItems()->get()->map(fn ($item) => [
            'title' => $item->title,
            'sort_order' => $item->sort_order,
            'deadline_at' => $item->deadline_at?->format('Y-m-d H:i:s'),
        ])->all();

        $series = TaskRecurrence::create([
            'created_by' => $task->created_by,
            'rule' => $rule,
            'weekdays' => array_values(array_unique(array_map('intval', $weekdays))),
            'anchor_on' => $anchor->toDateString(),
            'generated_through' => $anchor->toDateString(),
            'template' => $template,
        ]);
        $task->forceFill(['task_recurrence_id' => $series->id, 'occurs_on' => $anchor->toDateString()])->save();
        $this->extend($series->id, $now);

        return $series;
    }

    public function extendAll(CarbonImmutable $now): void
    {
        if (! Schema::hasTable('task_recurrences')) {
            return;
        }

        TaskRecurrence::query()->whereNull('stopped_at')
            ->whereDate('generated_through', '<', $now->addDays(42)->toDateString())
            ->chunkById(100, function ($series) use ($now): void {
                foreach ($series as $row) {
                    $this->extend($row->id, $now);
                }
            });
    }

    public function extend(int $id, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($id, $now): void {
            $series = TaskRecurrence::query()->lockForUpdate()->find($id);
            if (! $series || $series->stopped_at) {
                return;
            }

            $today = $now->setTimezone('Europe/Rome')->startOfDay();
            $through = $today->addDays(42);
            $anchor = CarbonImmutable::parse($series->anchor_on->toDateString(), 'Europe/Rome');
            $cursor = CarbonImmutable::parse($series->generated_through->toDateString(), 'Europe/Rome')->addDay();
            // After downtime, do not manufacture a backlog of missed repetitions.
            $cursor = $cursor->lt($today) ? $today : $cursor;
            if ($cursor->gt($through)) {
                return;
            }

            $template = $series->template;
            $board = TaskBoard::query()->find($template['task_board_id']);
            $column = $board?->columns()->where('slug', 'new')->first() ?? $board?->columns()->orderBy('sort_order')->first();
            if (! $board || ! $column || ! $board->room) {
                $series->update(['stopped_at' => $now]);
                return;
            }
            $members = $board->room->users()->whereIn('users.id', $template['assignee_ids'])->pluck('users.id')->all();
            $assignees = array_values(array_intersect($template['assignee_ids'], $members));
            if ($assignees === []) {
                $series->update(['stopped_at' => $now]);
                return;
            }
            $sort = (int) Task::query()->where('task_board_column_id', $column->id)->max('sort_order');
            for ($day = $cursor; $day->lte($through); $day = $day->addDay()) {
                if (! self::matches($series->rule, $series->weekdays, $anchor, $day)) {
                    continue;
                }

                $days = (int) $anchor->diffInDays($day);
                $occurrence = Task::query()->firstOrCreate([
                    'task_recurrence_id' => $series->id, 'occurs_on' => $day->toDateString(),
                ], [
                    'task_room_id' => $board->task_room_id, 'task_board_id' => $board->id,
                    'task_board_column_id' => $column->id, 'created_by' => $series->created_by,
                    'assigned_to' => $assignees[0], 'status' => 'new', 'type' => 'general',
                    'title' => $template['title'], 'description' => $template['description'],
                    'priority' => $template['priority'], 'sort_order' => ($sort += 10),
                    'starts_at' => self::shift($template['starts_at'], $days),
                    'deadline_at' => self::shift($template['deadline_at'], $days),
                    'deadline_has_time' => $template['deadline_has_time'],
                    'duration_minutes' => $template['duration_minutes'],
                    'category' => $template['category'] ?? null,
                    'reminder_policy' => $template['reminder_policy'] ?? null,
                    'reminder_at' => self::shift($template['reminder_at'] ?? null, $days),
                ]);

                if ($occurrence->wasRecentlyCreated) {
                    $occurrence->assignees()->sync($assignees);
                    foreach ($template['subtasks'] as $item) {
                        $occurrence->checklistItems()->create([
                            'title' => $item['title'], 'sort_order' => $item['sort_order'],
                            'deadline_at' => self::shift($item['deadline_at'], $days),
                        ]);
                    }
                }
            }
            $series->update(['generated_through' => $through->toDateString()]);
        });
    }

    public function stop(TaskRecurrence $series, User $actor, CarbonImmutable $now): void
    {
        abort_unless($this->canStop($series, $actor), 403);
        DB::transaction(function () use ($series, $now): void {
            $series = TaskRecurrence::query()->lockForUpdate()->findOrFail($series->id);
            if ($series->stopped_at) {
                return;
            }
            $series->update(['stopped_at' => $now]);
            // Retain today's task, completion history and any completed future occurrences.
            $series->tasks()->notClosed()->where('type', 'general')->where('is_academy_onboarding', false)
                ->whereDate('occurs_on', '>', $now->setTimezone('Europe/Rome')->toDateString())
                ->update(['status' => 'cancelled', 'cancelled_at' => $now]);
        });
    }

    public function canStop(TaskRecurrence $series, User $actor): bool
    {
        return (int) $series->created_by === (int) $actor->id || $actor->canManageTasks();
    }

    private static function shift(?string $value, int $days): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'Europe/Rome')->addDays($days)->format('Y-m-d H:i:s');
    }
}
