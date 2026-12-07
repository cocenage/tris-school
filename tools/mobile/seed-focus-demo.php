<?php

// CLI-only screenshot fixture. Never operates on a production database.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\DefaultTaskBoardService;
use Illuminate\Support\Facades\DB;

$expected = storage_path('app/mobile-dev/primary.sqlite');
$actual = config('database.connections.sqlite.database');
if (! $app->environment('mobiledev')
    || config('app.url') !== 'http://127.0.0.1:8765'
    || config('database.default') !== 'sqlite'
    || ! is_string($actual)
    || ! is_file($expected)
    || realpath($actual) !== realpath($expected)
    || config('database.connections.sqlite.url')
    || config('queue.default') !== 'sync'
    || config('services.telegram.bot_token')
    || config('services.telegram.scheduled_bot_token')
    || config('services.telegram.admin_chat_id')) {
    throw new RuntimeException('Refusing to seed outside the isolated mobile development database.');
}

$user = User::query()->where('email', 'mobile-qa@example.invalid')->firstOrFail();
$marker = '[mobile-dev:focus-screenshot:v1]';
$fixtures = fn () => Task::query()->where('assigned_to', $user->id)
    ->where('description', $marker)->where('is_academy_onboarding', false);

if (in_array('--clear', $argv, true)) {
    $count = DB::transaction(fn () => $fixtures()->delete());
    echo "Removed {$count} screenshot tasks.".PHP_EOL;
    exit(0);
}

$rows = [
    ['cleaning', 'Уборка квартиры · Navigli', '09:00', 'done', 'normal'],
    ['control', 'Проверить квартиру · Lodi', '10:30', 'new', 'high'],
    ['inventory', 'Доставить инвентарь · Lambrate', '12:00', 'new', 'normal'],
    ['coaching', 'Провести коучинг сотрудника', '13:30', 'new', 'normal'],
    ['antigoccia', 'Проверить душевую · Certosa', '15:00', 'new', 'normal'],
    ['general', 'Подготовить план смены на завтра', '17:00', 'new', 'normal'],
];

DB::transaction(function () use ($user, $marker, $fixtures, $rows): void {
    $service = app(DefaultTaskBoardService::class);
    $board = $service->board();
    $default = $service->defaultColumn();
    $done = $board->columns()->where('is_done_column', true)->first() ?? $default;
    $today = now()->startOfDay();

    foreach ($rows as $index => [$type, $title, $time, $status, $priority]) {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $start = $today->copy()->setTime($hour, $minute);
        $task = $fixtures()->where('title', $title)->first() ?? new Task;
        $task->fill([
            'type' => $type,
            'title' => $title,
            'description' => $marker,
            'task_room_id' => $board->task_room_id,
            'task_board_id' => $board->id,
            'task_board_column_id' => $status === 'done' ? $done->id : $default->id,
            'created_by' => $user->id,
            'assigned_to' => $user->id,
            'status' => $status,
            'priority' => $priority,
            'sort_order' => $index,
            'starts_at' => $start,
            'deadline_at' => $today->copy()->endOfDay(),
            'completed_at' => $status === 'done' ? $start : null,
            'cancelled_at' => null,
        ]);
        $task->saveQuietly();
        $task->assignees()->syncWithoutDetaching([$user->id]);
    }
});
echo 'Prepared '.count($rows).' screenshot tasks for the local QA administrator (ID '.$user->id.').'.PHP_EOL;
