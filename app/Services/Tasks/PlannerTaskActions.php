<?php

namespace App\Services\Tasks;

use App\Models\User;
use App\Services\Pulse\FocusDayService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Planner-specific commands. The HTTP boundary still checks role, shell and
 * preview mode; these commands retain assignment, time and source checks.
 * Domain publication and global task administration remain separate.
 */
final class PlannerTaskActions
{
    public function __construct(private FocusDayService $day) {}

    public function setCompletion(User $user, int $taskId, bool $done, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($user, $taskId, $done, $now): void {
            $task = $this->editableTask($user, $taskId, $now);
            $key = ['task_id' => $task->id, 'user_id' => $user->id];
            if ($done) {
                DB::table('focus_task_completions')->insertOrIgnore($key + ['completed_at' => $now]);
            } else {
                DB::table('focus_task_completions')->where($key)->delete();
            }
        });
    }

    private function editableTask(User $user, int $taskId, CarbonImmutable $now): \App\Models\Task
    {
        $task = PlannerTaskQueries::forDay($user, $now)->notClosed()->whereKey($taskId)->lockForUpdate()->first();
        abort_unless($task, 404);
        abort_if($task->is_academy_onboarding, 403);

        return $task;
    }

    public function setSubtaskCompletion(User $user, int $taskId, int $itemId, bool $done, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($user, $taskId, $itemId, $done, $now): void {
            $task = $this->editableTask($user, $taskId, $now);
            $item = $task->checklistItems()->lockForUpdate()->findOrFail($itemId);
            if ($item->is_done !== $done) {
                $item->toggleDone($user->id);
            }
        });
    }

    public function skipDailyForm(User $user, string $kind, string $date, bool $skip, CarbonImmutable $now): void
    {
        abort_unless(Schema::hasTable('daily_form_task_skips'), 503);
        $item = collect($this->day->snapshot($user, $now)['tasks'])->first(fn (array $task) =>
            ($task['kind'] ?? null) === $kind && ($task['form_date'] ?? null) === $date);
        abort_unless($item && in_array($item['daily_state'], ['active', 'skipped'], true), 409);
        $key = ['user_id' => $user->id, 'kind' => $kind, 'form_date' => $date];
        DB::transaction(function () use ($key, $now, $skip): void {
            if (Schema::hasTable('daily_form_task_occurrences')) {
                DB::table('daily_form_task_occurrences')->insertOrIgnore($key + ['opened_at' => $now]);
            }
            if ($skip) {
                DB::table('daily_form_task_skips')->insertOrIgnore($key + ['created_at' => $now]);
            } else {
                DB::table('daily_form_task_skips')->where($key)->delete();
            }
        });
    }
}
