<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/** Existing personal planner selection rules, shared by reads and commands. */
final class PlannerTaskQueries
{
    public static function assigned(User $user): Builder
    {
        return Task::query()->assignedTo($user);
    }

    public static function outstanding(User $user): Builder
    {
        return self::assigned($user)->notClosed()->whereNotExists(function ($query) use ($user): void {
            $query->selectRaw('1')->from('focus_task_completions')
                ->whereColumn('focus_task_completions.task_id', 'tasks.id')
                ->where('focus_task_completions.user_id', $user->id);
        });
    }

    public static function forDay(User $user, CarbonImmutable $now, bool $carry = true): Builder
    {
        $start = $now->startOfDay();
        $end = $start->addDay();
        $hasSubtaskDeadlines = Schema::hasTable('task_checklist_items') && Schema::hasColumn('task_checklist_items', 'deadline_at');

        return self::assigned($user)->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) use ($start, $end, $user, $carry, $hasSubtaskDeadlines): void {
                $q->where(fn (Builder $q) => $q->where('starts_at', '>=', $start)->where('starts_at', '<', $end))
                    ->orWhere(fn (Builder $q) => $q->where('deadline_at', '>=', $start)->where('deadline_at', '<', $end))
                    ->when($hasSubtaskDeadlines, fn (Builder $q) => $q->orWhereExists(function ($q) use ($start, $end): void {
                        $q->selectRaw('1')->from('task_checklist_items')
                            ->whereColumn('task_checklist_items.task_id', 'tasks.id')
                            ->where('task_checklist_items.deadline_at', '>=', $start)
                            ->where('task_checklist_items.deadline_at', '<', $end);
                    }))
                    ->when($carry, fn (Builder $query) => $query->orWhere(fn (Builder $q) => $q->notClosed()->where(fn (Builder $due) => $due->where('deadline_at', '<', $start)
                            ->orWhere('starts_at', '<', $start)
                            ->orWhere(fn (Builder $undated) => $undated->whereNull('starts_at')->whereNull('deadline_at')))
                        ->whereNotExists(function ($mark) use ($user): void {
                            $mark->selectRaw('1')->from('focus_task_completions')
                                ->whereColumn('focus_task_completions.task_id', 'tasks.id')->where('user_id', $user->id);
                        })))
                    ->when($carry, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->notClosed()->where('is_academy_onboarding', true)))
                    ->orWhere(fn (Builder $q) => $q->where('status', 'done')->where('completed_at', '>=', $start)->where('completed_at', '<', $end))
                    ->orWhereExists(function ($q) use ($user, $start, $end): void {
                        $q->selectRaw('1')->from('focus_task_completions')
                            ->whereColumn('focus_task_completions.task_id', 'tasks.id')->where('user_id', $user->id)
                            ->where('completed_at', '>=', $start)->where('completed_at', '<', $end);
                    });
            });
    }
}
