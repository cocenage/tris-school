<?php

namespace App\Services\Pulse;

use App\Models\Task;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class FocusDayService
{
    public function __construct(private EmployeeWorkCalendarService $calendar) {}

    public static function assigned(User $user): Builder
    {
        return Task::query()->where(function (Builder $query) use ($user): void {
            $query->where('assigned_to', $user->id)
                ->orWhereHas('assignees', fn (Builder $q) => $q->where('users.id', $user->id));
        });
    }

    public static function outstanding(User $user): Builder
    {
        return self::assigned($user)->notClosed()->whereNotExists(function ($query) use ($user): void {
            $query->selectRaw('1')->from('focus_task_completions')
                ->whereColumn('focus_task_completions.task_id', 'tasks.id')
                ->where('focus_task_completions.user_id', $user->id);
        });
    }

    private function today(User $user, CarbonImmutable $now): Builder
    {
        $start = $now->startOfDay();
        $end = $start->addDay();

        return self::assigned($user)->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) use ($start, $end, $user): void {
                $q->where(fn (Builder $q) => $q->where('starts_at', '>=', $start)->where('starts_at', '<', $end))
                    ->orWhere(fn (Builder $q) => $q->where('deadline_at', '>=', $start)->where('deadline_at', '<', $end))
                    ->orWhere(fn (Builder $q) => $q->notClosed()->where('deadline_at', '<', $start)
                        ->whereNotExists(function ($mark) use ($user): void {
                            $mark->selectRaw('1')->from('focus_task_completions')
                                ->whereColumn('focus_task_completions.task_id', 'tasks.id')->where('user_id', $user->id);
                        }))
                    ->orWhere(fn (Builder $q) => $q->where('status', 'done')->where('completed_at', '>=', $start)->where('completed_at', '<', $end))
                    ->orWhereExists(function ($q) use ($user, $start, $end): void {
                        $q->selectRaw('1')->from('focus_task_completions')
                            ->whereColumn('focus_task_completions.task_id', 'tasks.id')->where('user_id', $user->id)
                            ->where('completed_at', '>=', $start)->where('completed_at', '<', $end);
                    });
            });
    }

    public function snapshot(User $user, CarbonImmutable $now): array
    {
        $tasks = $this->today($user, $now)->get();
        $marks = DB::table('focus_task_completions')->where('user_id', $user->id)
            ->whereIn('task_id', $tasks->modelKeys())->pluck('completed_at', 'task_id');
        $items = $tasks->map(function (Task $task) use ($marks, $now): array {
            $marked = $marks->get($task->id);
            $time = $task->starts_at ?? $task->deadline_at;
            $done = $marked !== null || $task->isDone();
            return [
                'id' => $task->id,
                'title' => $task->title,
                'time' => $time?->copy()->setTimezone('Europe/Rome')->format('H:i'),
                'sort_at' => $time?->timestamp,
                'done' => $done,
                'editable' => ! $task->isDone(),
                'marked_at' => $marked ? CarbonImmutable::parse($marked, config('app.timezone'))->toIso8601String() : null,
                'overdue' => ! $done && $task->deadline_at && $task->deadline_at->lt($now),
                'url' => route('page-tasks.show', ['task' => $task->id], false),
                'completion_url' => route('focus.task.completion', ['task' => $task->id], false),
            ];
        })->sortBy(fn (array $item) => $item['sort_at'] ?? PHP_INT_MAX)->values()->all();

        $days = null;
        if (in_array($user->role, ['cleaner', 'supervisor'], true)) {
            $start = $now->startOfMonth();
            $end = $now->endOfMonth();
            $days = $this->calendar->forEmployee($user, $start, $end)->values()
                ->map(fn (array $day) => ['date' => $day['date'], 'state' => $day['state'], 'pending' => (bool) $day['pending']])->all();
        }

        return ['tasks' => $items, 'calendar' => $days,
            'calendar_url' => $days !== null ? route('page-profile.calendar', [], false) : null];
    }

    public function setCompletion(User $user, int $taskId, bool $done, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($user, $taskId, $done, $now): void {
            $task = self::assigned($user)->notClosed()->whereKey($taskId)->lockForUpdate()->first();
            abort_unless($task && $this->today($user, $now)->whereKey($taskId)->exists(), 404);
            $key = ['task_id' => $task->id, 'user_id' => $user->id];
            if ($done) {
                DB::table('focus_task_completions')->insertOrIgnore($key + ['completed_at' => $now]);
            } else {
                DB::table('focus_task_completions')->where($key)->delete();
            }
        });
    }
}
