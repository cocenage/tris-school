<?php

namespace App\Services\Tasks;

use App\Models\ShiftPlan;
use App\Models\Task;
use App\Models\TaskRoom;
use App\Models\User;
use App\Services\RolePreviewContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ShiftPlanningTaskService
{
    public static function ready(): bool
    {
        return Schema::hasTable('shift_planning_settings');
    }

    public function eligibleUsers()
    {
        return User::query()->activeStaff()->whereIn('role', ['admin', 'supervisor']);
    }

    public function settings(): array
    {
        $row = DB::table('shift_planning_settings')->where('id', 1)->first();

        return [
            'enabled' => filter_var($row->enabled, FILTER_VALIDATE_BOOLEAN) || $row->enabled === 't',
            'assignee_ids' => array_map('intval', json_decode($row->assignee_ids, true, 512, JSON_THROW_ON_ERROR)),
        ];
    }

    // Acquire the same database write lock for configuration, generation and publication.
    // The no-op UPDATE also serializes writers on SQLite, where FOR UPDATE is ignored.
    public function lockSettings(): void
    {
        DB::table('shift_planning_settings')->where('id', 1)->update(['id' => 1]);
    }

    public function configure(User $actor, bool $enabled, array $assigneeIds): void
    {
        abort_unless($actor->isApproved() && $actor->role === 'admin', 403);
        app(RolePreviewContext::class)->assertWritable();
        $data = Validator::make(['assignee_ids' => $assigneeIds], [
            'assignee_ids' => array_filter(['array', $enabled ? 'required' : 'present', $enabled ? 'min:1' : null]),
            'assignee_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->where(
                fn ($query) => $query->where('is_active', true)->where('status', 'approved')->whereIn('role', ['admin', 'supervisor'])
            )],
        ])->validate();

        DB::transaction(function () use ($enabled, $data): void {
            $this->lockSettings();
            DB::table('shift_planning_settings')->where('id', 1)->update([
                'enabled' => $enabled,
                'assignee_ids' => json_encode(array_values(array_map('intval', $data['assignee_ids'])), JSON_THROW_ON_ERROR),
            ]);
            $this->syncLocked(CarbonImmutable::now('Europe/Rome'));
        }, 3);
    }

    public static function key(string $date): string
    {
        return 'shift_plan:'.$date;
    }

    public function task(string $date): ?Task
    {
        if (! self::ready()) {
            return null;
        }

        return Task::query()->where('recurring_key', self::key($date))->first();
    }

    public function canOpen(?User $actor, ?string $date = null): bool
    {
        if (! $actor?->isApproved() || ! in_array($actor->role, ['admin', 'supervisor'], true)) {
            return false;
        }
        if ($actor->role === 'admin') {
            return true;
        }
        if (! self::ready()) {
            return false;
        }

        $date ??= now('Europe/Rome')->addDay()->toDateString();

        return Task::query()->where('recurring_key', self::key($date))
            ->where('status', '!=', 'cancelled')
            ->whereHas('assignees', fn ($query) => $query->where('users.id', $actor->id))->exists();
    }

    public function sync(?CarbonImmutable $now = null): void
    {
        if (! self::ready()) {
            return;
        }

        DB::transaction(function () use ($now): void {
            $this->lockSettings();
            $this->syncLocked(($now ?? CarbonImmutable::now('Europe/Rome'))->setTimezone('Europe/Rome'));
        }, 3);
    }

    private function syncLocked(CarbonImmutable $now): void
    {
        $date = $now->addDay()->toDateString();
        $key = self::key($date);

        // A plan can only be published for tomorrow; expired tasks must not carry over.
        Task::query()->where('type', 'shift_plan')->where('recurring_key', '<', $key)->notClosed()
            ->update(['status' => 'cancelled', 'cancelled_at' => $now]);

        $task = $this->task($date);
        $plan = ShiftPlan::query()->whereDate('date', $date)->first();
        if ($plan?->published_at) {
            if ($task && ! $task->isDone() && ! $task->isCancelled()) {
                $this->complete($date, $plan->published_by, $plan->published_at);
            }

            return;
        }

        $settings = $this->settings();
        $ids = $settings['enabled']
            ? $this->eligibleUsers()->whereIn('id', $settings['assignee_ids'])->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        if ($ids === []) {
            if ($task && ! $task->isDone() && ! $task->isCancelled()) {
                $task->update(['status' => 'cancelled', 'cancelled_at' => $now]);
            }

            return;
        }
        if ($task?->isDone()) {
            return;
        }

        if ($task === null) {
            $room = TaskRoom::query()->firstOrCreate(
                ['title' => 'Регулярные задачи', 'description' => 'shift-planning-system'],
                ['status' => 'active', 'icon' => 'calendar-days']
            );
            $task = Task::create([
                'task_room_id' => $room->id,
                'type' => 'shift_plan',
                'recurring_key' => $key,
                'completion_mode' => 'any',
                'title' => 'Планирование смены',
                'starts_at' => $now->startOfDay(),
                'status' => 'new',
                'priority' => 'normal',
            ]);
        } elseif ($task->isCancelled()) {
            $task->update(['status' => 'new', 'cancelled_at' => null]);
        }

        $task->assignees()->sync($ids);
    }

    // Caller holds the settings lock and the publication transaction.
    public function complete(string $date, ?int $actorId, $publishedAt): void
    {
        Task::query()->where('recurring_key', self::key($date))->notClosed()
            ->update([
                'status' => 'done',
                'completed_by' => $actorId,
                'completed_at' => $publishedAt,
                'cancelled_at' => null,
            ]);
    }
}
