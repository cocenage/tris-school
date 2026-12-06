<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\Learning\LearningCatalog;

final class AcademyOnboardingTask
{
    public function __construct(private DefaultTaskBoardService $boards) {}

    public function ensureFor(User $user): void
    {
        if (! $user->academy_onboarding_pending || ! $user->isApproved() || ! in_array($user->role, ['cleaner', 'supervisor'], true)) {
            return;
        }

        DB::transaction(function () use ($user): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! $locked->academy_onboarding_pending || ! $locked->isApproved() || ! in_array($locked->role, ['cleaner', 'supervisor'], true)) {
                return;
            }

            // The user lock serializes creation, including retries after login.
            if (Task::query()->where('assigned_to', $locked->id)->where('is_academy_onboarding', true)->exists()) {
                $locked->forceFill(['academy_onboarding_pending' => false])->save();
                return;
            }

            $column = $this->boards->defaultColumn();
            $board = $this->boards->board();
            $task = new Task([
                'type' => 'general',
                'task_room_id' => $board->task_room_id,
                'task_board_id' => $board->id,
                'task_board_column_id' => $column->id,
                'created_by' => $locked->approved_by,
                'assigned_to' => $locked->id,
                'title' => 'Обучение · Знакомство с Академией',
                'description' => $locked->role === 'supervisor'
                    ? 'Познакомься с Фокусом, Планером, заявками, контролями и материалами для супервайзеров в Базе знаний.'
                    : 'Познакомься с Фокусом, Планером, заявками, квартирами и рабочими инструкциями в Базе знаний.',
                'status' => 'new',
                'priority' => 'normal',
                'starts_at' => now(),
            ]);
            $task->forceFill(['is_academy_onboarding' => true])->save();
            $task->assignees()->syncWithoutDetaching([$locked->id]);
            $locked->forceFill(['academy_onboarding_pending' => false])->save();
        });
    }

    /** Only persisted, non-empty course completion may close this system task. */
    public function completeIfPassed(User $user, LearningCatalog $catalog): void
    {
        if (! $user->isApproved() || ! in_array($user->role, ['cleaner', 'supervisor'], true)
            || ! Schema::hasColumn('tasks', 'is_academy_onboarding')) {
            return;
        }

        DB::transaction(function () use ($user, $catalog): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! $locked->isApproved() || ! in_array($locked->role, ['cleaner', 'supervisor'], true)) {
                return;
            }

            $tasks = Task::query()->where('assigned_to', $locked->id)
                ->where('is_academy_onboarding', true)->notClosed()->lockForUpdate()->get();
            if ($tasks->isEmpty()) {
                return;
            }

            $progress = $catalog->progress($locked, $catalog->lessons($locked)->get());
            if (! $progress['total'] || $progress['completed'] !== $progress['total']) {
                return;
            }

            foreach ($tasks as $task) {
                $doneColumn = $task->board?->columns()->where('is_done_column', true)->first();
                // The normal Task model deliberately rejects manual edits of onboarding.
                Task::query()->whereKey($task->id)->where('assigned_to', $locked->id)
                    ->where('is_academy_onboarding', true)->notClosed()->update([
                        'status' => 'done',
                        'completed_at' => now(),
                        'cancelled_at' => null,
                        'task_board_column_id' => $doneColumn?->id ?? $task->task_board_column_id,
                    ]);
            }
        });
    }
}
