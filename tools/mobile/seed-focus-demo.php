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

$users = User::query()->where('status', 'approved')->where('is_active', true)
    ->whereIn('role', ['admin', 'supervisor', 'cleaner']);
if (in_array('--list', $argv, true)) {
    foreach ($users->orderBy('id')->get() as $person) {
        echo $person->id.' | '.$person->name.' | '.$person->role.PHP_EOL;
    }
    exit(0);
}
$userId = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--user=')) {
        $value = substr($arg, 7);
        if (! ctype_digit($value) || (int) $value < 1) {
            throw new RuntimeException('Use --user=ID from --list.');
        }
        $userId = (int) $value;
    }
}
$user = $userId ? $users->whereKey($userId)->firstOrFail()
    : $users->where('email', 'mobile-qa@example.invalid')->firstOrFail();
$marker = '[mobile-dev:focus-screenshot:v1]';
$fullFlag = storage_path('app/mobile-dev/pulse-full-'.$user->id.'.flag');
$fixtures = fn () => Task::query()->where('description', $marker)->where('is_academy_onboarding', false);

if (in_array('--clear', $argv, true)) {
    $count = DB::transaction(fn () => $fixtures()->where('assigned_to', $user->id)->delete());
    if (is_file($fullFlag)) unlink($fullFlag);
    echo "Removed {$count} screenshot tasks and disabled full Pulse demo.".PHP_EOL;
    exit(0);
}

$rows = [
    ['cleaning', 'Уборка квартиры · Navigli', '09:00', 'new', 'normal'],
    ['control', 'Проверить квартиру · Lodi', '10:30', 'new', 'high'],
    ['inventory', 'Доставить инвентарь · Lambrate', '12:00', 'new', 'normal'],
    ['coaching', 'Провести коучинг сотрудника', '13:30', 'new', 'normal'],
    ['antigoccia', 'Проверить душевую · Certosa', '15:00', 'new', 'normal'],
    ['general', 'Подготовить план смены на завтра', '17:00', 'new', 'normal'],
    ['cleaning', 'Уборка квартиры · Lodi', '08:00', 'done', 'normal'],
    ['general', 'Проверить остатки инвентаря', '16:00', 'overdue', 'urgent'],
];

DB::transaction(function () use ($user, $marker, $fixtures, $rows): void {
    $service = app(DefaultTaskBoardService::class);
    $board = $service->board();
    $default = $service->defaultColumn();
    $done = $board->columns()->where('is_done_column', true)->first() ?? $default;
    $now = now('Europe/Rome');
    $today = $now->copy()->startOfDay();
    $end = $today->copy()->endOfDay();

    foreach ($rows as $index => [$type, $title, $time, $status, $priority]) {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $start = $today->copy()->setTime($hour, $minute);
        $deadline = $end->copy();
        if ($status === 'overdue') {
            $start = $now->copy()->subHours(2);
            $deadline = $now->copy()->subHour();
        } elseif ($status === 'done') {
            $start = $now->copy()->subMinutes(30)->max($today);
        } elseif ($type === 'control') {
            $start = $now->copy()->subMinutes(5)->max($today);
            $deadline = $now->copy()->addMinutes(30)->min($end);
        } else {
            $start = $now->copy()->addMinutes(20 + $index * 15)->min($end);
        }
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
            'deadline_at' => $deadline,
            'completed_at' => $status === 'done' ? $start : null,
            'cancelled_at' => null,
        ]);
        $task->saveQuietly();
        $task->assignees()->sync([$user->id]);
        DB::table('focus_task_completions')->where('task_id', $task->id)->delete();
    }
});
if (in_array('--full', $argv, true)) {
    if (file_put_contents($fullFlag, '1', LOCK_EX) === false) throw new RuntimeException('Unable to enable full Pulse demo.');
} elseif (is_file($fullFlag)) {
    unlink($fullFlag);
}
echo 'Prepared '.count($rows).' personal screenshot tasks for '.$user->name.' (ID '.$user->id.').'.PHP_EOL;
echo 'Full Pulse demo: '.(is_file($fullFlag) ? 'ON' : 'OFF').PHP_EOL;
foreach (\App\Services\Pulse\FocusDayService::assigned($user)->where('description', $marker)->get() as $task) {
    echo $task->typeLabel().' | '.$task->title.' | '.$task->starts_at?->format('d.m H:i').' | '.$task->status.PHP_EOL;
}
