<?php

namespace App\Services\Pulse;

use App\Models\Task;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\Calendar\CalendarEventsService;
use App\Services\Authorization\SupervisorPanelAccess;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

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

    private function today(User $user, CarbonImmutable $now, bool $carry = true): Builder
    {
        $start = $now->startOfDay();
        $end = $start->addDay();

        return self::assigned($user)->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) use ($start, $end, $user, $carry): void {
                $q->where(fn (Builder $q) => $q->where('starts_at', '>=', $start)->where('starts_at', '<', $end))
                    ->orWhere(fn (Builder $q) => $q->where('deadline_at', '>=', $start)->where('deadline_at', '<', $end))
                    ->when($carry, fn (Builder $query) => $query->orWhere(fn (Builder $q) => $q->notClosed()->where('deadline_at', '<', $start)
                        ->whereNotExists(function ($mark) use ($user): void {
                            $mark->selectRaw('1')->from('focus_task_completions')
                                ->whereColumn('focus_task_completions.task_id', 'tasks.id')->where('user_id', $user->id);
                        })))
                    ->orWhere(fn (Builder $q) => $q->where('status', 'done')->where('completed_at', '>=', $start)->where('completed_at', '<', $end))
                    ->orWhereExists(function ($q) use ($user, $start, $end): void {
                        $q->selectRaw('1')->from('focus_task_completions')
                            ->whereColumn('focus_task_completions.task_id', 'tasks.id')->where('user_id', $user->id)
                            ->where('completed_at', '>=', $start)->where('completed_at', '<', $end);
                    });
            });
    }

    public function snapshot(User $user, CarbonImmutable $now, ?CarbonImmutable $selected = null): array
    {
        $selected ??= $now;
        $isToday = $selected->toDateString() === $now->toDateString();
        $tasks = $this->today($user, $selected, $isToday)->get();
        $marks = DB::table('focus_task_completions')->where('user_id', $user->id)
            ->whereIn('task_id', $tasks->modelKeys())->pluck('completed_at', 'task_id');
        $items = $tasks->map(function (Task $task) use ($marks, $now, $isToday): array {
            $marked = $marks->get($task->id);
            $time = $task->starts_at ?? $task->deadline_at;
            $done = $marked !== null || $task->isDone();
            return [
                'id' => $task->id,
                'title' => $task->title,
                'time' => $time?->copy()->setTimezone('Europe/Rome')->format('H:i'),
                'sort_at' => $time?->timestamp,
                'done' => $done,
                'editable' => $isToday && ! $task->isDone(),
                'marked_at' => $marked ? CarbonImmutable::parse($marked, config('app.timezone'))->toIso8601String() : null,
                'overdue' => ! $done && $task->deadline_at && $task->deadline_at->lt($now),
                'url' => route('page-tasks.show', ['task' => $task->id], false),
                'completion_url' => route('focus.task.completion', ['task' => $task->id], false),
            ];
        })->sortBy(fn (array $item) => $item['sort_at'] ?? PHP_INT_MAX)->values()->all();

        $days = null;
        if (in_array($user->role, ['cleaner', 'supervisor'], true)) {
            $start = $selected->startOfMonth()->startOfWeek(1);
            $end = $selected->endOfMonth()->endOfWeek(0);
            $days = $this->calendar->forEmployee($user, $start, $end)->values()
                ->map(fn (array $day) => ['date' => $day['date'], 'state' => $day['state'], 'pending' => (bool) $day['pending']])->all();
        }

        return ['tasks' => $items, 'calendar' => $days,
            'calendar_url' => $days !== null ? route('page-profile.calendar', [], false) : null];
    }

    public function planner(User $viewer, CarbonImmutable $now, CarbonImmutable $selected, string $scope, ?int $employeeId): array
    {
        if ($scope === 'mine') {
            return $this->snapshot($viewer, $now, $selected) + ['scope' => 'mine', 'date' => $selected->toDateString()]
                + $this->calendarEvents($viewer, $selected);
        }

        Gate::forUser($viewer)->authorize('view-employee-calendars');
        $employees = User::query()->activeStaff()->whereIn('role', ['cleaner', 'supervisor'])
            ->orderBy('name')->orderBy('id')->get();
        $start = $selected->startOfMonth()->startOfWeek(1);
        $end = $selected->endOfMonth()->endOfWeek(0);
        if ($scope === 'employee') {
            $employee = $employees->firstWhere('id', $employeeId);
            abort_unless($employee, 404);
            $projection = $this->calendar->forEmployee($employee, $start, $end);
            return ['scope' => 'employee', 'date' => $selected->toDateString(),
                'employee' => ['id' => $employee->id, 'name' => $employee->name, 'avatar' => $employee->avatar_url],
                'calendar' => $projection->values()->map(fn (array $day) => [
                    'date' => $day['date'], 'state' => $day['state'], 'pending' => (bool) $day['pending'],
                ])->all(), 'tasks' => [],
                'calendar_url' => route('employees.calendar', ['employee' => $employee->id], false)];
        }

        $projection = $this->calendar->forEmployees($employees, $start, $end);
        $days = [];
        for ($cursor = $start; $cursor->lte($end); $cursor = $cursor->addDay()) {
            $key = $cursor->toDateString();
            $working = $projection->filter(fn ($calendar) => ($calendar->get($key)['state'] ?? null) === 'planned_work')->count();
            $days[] = ['date' => $key, 'working' => $working];
        }
        $date = $selected->toDateString();
        $people = $employees->map(function (User $employee) use ($projection, $date): array {
            $day = $projection->get($employee->id)?->get($date);
            return ['id' => $employee->id, 'name' => $employee->name, 'avatar' => $employee->avatar_url,
                'state' => $day['state'] ?? 'unknown_schedule', 'pending' => (bool) ($day['pending'] ?? false)];
        })->all();

        return ['scope' => 'team', 'date' => $date, 'calendar' => $days, 'employees' => $people, 'tasks' => []]
            + $this->calendarEvents($viewer, $selected);
    }

    /**
     * Public work events only, with the same category permissions as the
     * existing general calendar. Absence details stay in staff calendars.
     */
    private function calendarEvents(User $viewer, CarbonImmutable $selected): array
    {
        $allowed = array_intersect(
            app(SupervisorPanelAccess::class)->allowedCalendarTypes($viewer),
            ['workflow', 'finance', 'holiday', 'peak', 'strike']
        );
        if ($allowed === []) {
            return ['events' => [], 'event_counts' => []];
        }

        $start = $selected->startOfMonth()->startOfWeek(1);
        $end = $selected->endOfMonth()->endOfWeek(0);
        $events = app(CalendarEventsService::class)
            ->getExpandedEvents(Carbon::instance($start), Carbon::instance($end)->endOfDay())
            ->filter(fn (array $event) => in_array($event['type'], $allowed, true));
        $counts = [];
        $items = [];
        $date = $selected->toDateString();

        foreach ($events as $event) {
            $first = $event['start']->toDateString();
            $last = $event['end']->toDateString();
            for ($cursor = $start; $cursor->lte($end); $cursor = $cursor->addDay()) {
                $key = $cursor->toDateString();
                if ($key >= $first && $key <= $last) {
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
            if ($date >= $first && $date <= $last) {
                $items[] = [
                    'id' => (string) $event['id'],
                    'title' => $event['title'],
                    'type' => $event['type'],
                    'start' => $first,
                    'end' => $last,
                ];
            }
        }

        return ['events' => $items, 'event_counts' => $counts];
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
