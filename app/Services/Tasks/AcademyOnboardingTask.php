<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\UserFormGuide;

final class AcademyOnboardingTask
{
    public const GUIDE_PREFIX = 'tris-academy-intro-v3-step-';
    public const LEGACY_GUIDE_PREFIX = 'tris-academy-intro-v2-step-';
    public const GUIDE_IDS = ['focus', 'planner', 'tasks', 'quick-actions', 'requests', 'checks', 'knowledge', 'search', 'apartments', 'menu', 'profile', 'widgets'];
    public const GUIDE_STEPS = 12;

    public function __construct(private DefaultTaskBoardService $boards) {}

    public function ensureFor(User $user): void
    {
        if ((! $user->academy_onboarding_pending && $user->role !== 'admin') || ! $user->isApproved() || ! in_array($user->role, ['cleaner', 'supervisor', 'admin'], true)) {
            return;
        }

        if (! Schema::hasColumn('tasks', 'is_academy_onboarding') || ! Schema::hasColumn('users', 'academy_onboarding_pending')) {
            return;
        }

        DB::transaction(function () use ($user): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ((! $locked->academy_onboarding_pending && $locked->role !== 'admin') || ! $locked->isApproved() || ! in_array($locked->role, ['cleaner', 'supervisor', 'admin'], true)) {
                return;
            }

            // The user lock serializes creation, including retries after login.
            if (Task::query()->where('assigned_to', $locked->id)->where('is_academy_onboarding', true)->exists()) {
                if ($locked->academy_onboarding_pending) {
                    $locked->forceFill(['academy_onboarding_pending' => false])->save();
                }
                return;
            }

            if ($this->guideProgress($locked) >= self::GUIDE_STEPS || $this->legacyComplete($locked)) {
                if ($locked->academy_onboarding_pending) {
                    $locked->forceFill(['academy_onboarding_pending' => false])->save();
                }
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
                'description' => in_array($locked->role, ['supervisor', 'admin'], true)
                    ? 'Познакомься с Фокусом, Планером, задачами, быстрыми действиями, поиском, заявками, контролями, Базой знаний и профилем.'
                    : 'Познакомься с Фокусом, Планером, быстрыми действиями, поиском, заявками, квартирами, контролями, Базой знаний и профилем.',
                'status' => 'new',
                'priority' => 'normal',
                'starts_at' => now(),
            ]);
            $task->forceFill(['is_academy_onboarding' => true])->save();
            $task->assignees()->syncWithoutDetaching([$locked->id]);
            $locked->forceFill(['academy_onboarding_pending' => false])->save();
        });
    }

    private function legacyComplete(User $user): bool
    {
        if (! Schema::hasTable('user_form_guides')) return false;
        return UserFormGuide::query()->where('user_id', $user->id)
            ->whereIn('form_key', array_map(fn ($step) => self::LEGACY_GUIDE_PREFIX.$step, range(1, 6)))
            ->whereNotNull('seen_at')->distinct()->count('form_key') === 6;
    }

    public function guideProgress(User $user): int
    {
        if (! Schema::hasTable('user_form_guides')) return 0;
        $seen = UserFormGuide::query()->where('user_id', $user->id)
            ->whereIn('form_key', array_map(fn ($id) => self::GUIDE_PREFIX.$id, self::GUIDE_IDS))
            ->whereNotNull('seen_at')->pluck('form_key');
        $progress = 0;
        for ($step = 1; $step <= self::GUIDE_STEPS; $step++) {
            if (! $seen->contains(self::GUIDE_PREFIX.self::GUIDE_IDS[$step - 1])) break;
            $progress = $step;
        }
        return $progress;
    }

    public function acknowledgeGuideStep(User $user, int $step): int
    {
        abort_unless($user->isApproved() && in_array($user->role, ['cleaner', 'supervisor', 'admin'], true), 403);
        $this->ensureFor($user);
        return DB::transaction(function () use ($user, $step): int {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($locked->isApproved() && in_array($locked->role, ['cleaner', 'supervisor', 'admin'], true), 403);
            $progress = $this->guideProgress($locked);
            abort_if($step < 1 || $step > self::GUIDE_STEPS || $step > $progress + 1, 422);
            if ($step === $progress + 1) {
                UserFormGuide::updateOrCreate(['user_id' => $locked->id, 'form_key' => self::GUIDE_PREFIX.self::GUIDE_IDS[$step - 1]], ['seen_at' => now()]);
                $progress = $step;
            }
            if ($progress === self::GUIDE_STEPS && Schema::hasColumn('tasks', 'is_academy_onboarding')) {
                $tasks = Task::query()->where('assigned_to', $locked->id)
                    ->where('is_academy_onboarding', true)->notClosed()->lockForUpdate()->get();
                foreach ($tasks as $task) {
                    $doneColumn = $task->board?->columns()->where('is_done_column', true)->first();
                    Task::query()->whereKey($task->id)->where('assigned_to', $locked->id)
                        ->where('is_academy_onboarding', true)->notClosed()->update([
                            'status' => 'done', 'completed_at' => now(), 'cancelled_at' => null,
                            'task_board_column_id' => $doneColumn?->id ?? $task->task_board_column_id,
                        ]);
                }
            }
            return $progress;
        });
    }
}
