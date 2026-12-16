<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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

        return self::assigned($user)->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) use ($start, $end, $user, $carry): void {
                $q->where(fn (Builder $q) => $q->where('starts_at', '>=', $start)->where('starts_at', '<', $end))
                    ->orWhere(fn (Builder $q) => $q->where('deadline_at', '>=', $start)->where('deadline_at', '<', $end))
                    ->when($carry, fn (Builder $query) => $query->orWhere(fn (Builder $q) => $q->notClosed()->where('deadline_at', '<', $start)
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
