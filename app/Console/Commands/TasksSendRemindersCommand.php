<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Services\Tasks\TaskTelegramNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class TasksSendRemindersCommand extends Command
{
    protected $signature = 'tasks:send-reminders';
    protected $description = 'Process explicitly scheduled task reminders';

    public function handle(TaskTelegramNotificationService $telegram): int
    {
        if (! Schema::hasColumn('tasks', 'reminder_at')) {
            return self::SUCCESS;
        }

        Task::query()->notClosed()
            ->whereNotNull('reminder_at')
            ->whereNull('reminder_processed_at')
            ->where('reminder_at', '<=', now())
            ->with(['assignees', 'assignee', 'room', 'board', 'column'])
            ->chunkById(100, function ($tasks) use ($telegram): void {
                foreach ($tasks as $task) {
                    $telegram->notifyTaskReminder($task);
                    // Delivery outcomes are tracked individually by TaskNotification.
                    Task::query()->whereKey($task->id)
                        ->where('reminder_at', $task->reminder_at)
                        ->whereNull('reminder_processed_at')
                        ->update(['reminder_processed_at' => now()]);
                }
            });

        return self::SUCCESS;
    }
}
