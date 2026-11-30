<?php

namespace App\Console\Commands;

use App\Models\Task;
use App\Models\TaskRoom;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FocusDemoCommand extends Command
{
    protected $signature = 'tris:focus-demo {user? : Employee ID}';
    protected $description = 'Create a sample Focus workday in the isolated mobile DEV database';

    public function handle(): int
    {
        $path = config('database.connections.sqlite.database');
        $expected = realpath(storage_path('app/mobile-dev/primary.sqlite'));
        if (! app()->environment('mobiledev') || config('database.default') !== 'sqlite'
            || ! is_string($path) || ! $expected || realpath($path) !== $expected
            || config('database.connections.sqlite.url')) {
            $this->error('Refusing to write: use the isolated mobiledev primary.sqlite database.');
            return self::FAILURE;
        }

        foreach (['users', 'tasks', 'task_rooms', 'task_room_user', 'task_assignees', 'task_boards', 'task_board_columns', 'focus_task_completions'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error('Missing mobiledev table: '.$table);
                return self::FAILURE;
            }
        }

        $users = User::query()->where('status', 'approved')->where('is_active', true)
            ->whereIn('role', ['admin', 'supervisor', 'cleaner'])->orderBy('id')->get(['id', 'name', 'role']);
        if ($users->isEmpty()) {
            $this->error('No approved active employees in mobiledev.');
            return self::FAILURE;
        }

        $id = $this->argument('user');
        if ($id === null) {
            $this->table(['ID', 'Name', 'Role'], $users->map(fn (User $user) => [$user->id, $user->name, $user->role])->all());
            $id = $this->ask('Employee ID', (string) $users->first()->id);
        }
        $user = $users->first(fn (User $user) => (string) $user->id === (string) $id);
        if (! $user) {
            $this->error('Select an approved active employee from mobiledev.');
            return self::FAILURE;
        }

        $today = now('Europe/Rome')->startOfDay();
        $marker = 'tris-focus-demo-v1';
        $items = [
            ['Проверить график', '09:00'],
            ['Проверить выезды гостей', '10:30'],
            ['Контроль квартиры Navigli', '12:30'],
            ['Получить инвентарь', '15:00'],
            ['Подвести итоги дня', '18:00'],
        ];

        Model::withoutEvents(function () use ($user, $today, $marker, $items): void {
            DB::transaction(function () use ($user, $today, $marker, $items): void {
                $room = TaskRoom::firstOrCreate(
                    ['created_by' => $user->id, 'title' => 'FOCUS DEMO', 'description' => $marker],
                    ['status' => 'active']
                );
                $room->users()->syncWithoutDetaching([$user->id => ['role' => 'owner']]);
                foreach ($items as $index => [$title, $time]) {
                    $task = Task::updateOrCreate([
                        'task_room_id' => $room->id,
                        'assigned_to' => $user->id,
                        'title' => $title,
                        'description' => $marker.':'.$today->toDateString(),
                    ], [
                        'created_by' => $user->id,
                        'status' => 'new',
                        'priority' => 'normal',
                        'starts_at' => $today->copy()->setTimeFromTimeString($time),
                        'deadline_at' => null,
                        'completed_at' => null,
                        'cancelled_at' => null,
                        'sort_order' => $index,
                    ]);
                    $task->assignees()->syncWithoutDetaching([$user->id]);
                }
            });
        });

        $this->info('FOCUS DEMO: '.count($items).' tasks for #'.$user->id.' on '.$today->toDateString().' (Europe/Rome).');
        $this->line('Open Focus again. Existing personal completion marks are preserved on rerun.');
        return self::SUCCESS;
    }
}
