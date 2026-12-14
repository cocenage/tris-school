<?php

// Tinker only: synthetic working-calendar events, never production.
if (PHP_SAPI !== 'cli' || ! app()->environment('mobiledev')
    || config('app.url') !== 'http://127.0.0.1:8765'
    || config('database.default') !== 'sqlite'
    || ! is_file(storage_path('app/mobile-dev/primary.sqlite'))
    || realpath((string) config('database.connections.sqlite.database')) !== realpath(storage_path('app/mobile-dev/primary.sqlite'))
    || config('database.connections.sqlite.url')
    || config('queue.default') !== 'sync'
    || config('services.telegram.bot_token')
    || config('services.telegram.scheduled_bot_token')
    || config('services.telegram.admin_chat_id')) {
    throw new RuntimeException('Refusing to seed calendar outside isolated DEV.');
}

$today = now('Europe/Rome')->startOfDay();
$fixtures = [
    ['workflow', 'Проверка инвентаря', 0, 0, 'Проверить остатки инвентаря и подготовить перечень необходимых материалов.', 50],
    ['finance', 'Подготовка расчётов', 0, 1, 'Сверить рабочие часы и подготовить данные для расчётов.', 60],
    ['holiday', 'Учебное событие', 1, 1, 'Демонстрационное событие для проверки календаря.', 40],
    ['peak', 'Повышенная нагрузка', 2, 4, 'Проверить состав команды на период повышенной нагрузки.', 80],
    ['strike', 'Транспортные ограничения', 3, 3, 'Тестовое событие, не реальное транспортное предупреждение.', 70],
    ['workflow', 'Обучение команды', 4, 5, 'Длинное описание для проверки свёрнутого текста и раскрытия события в календаре команды.', 50],
];
\Illuminate\Support\Facades\DB::transaction(function () use ($fixtures, $today) {
    foreach ($fixtures as [$type, $title, $start, $end, $description, $priority]) {
        \App\Models\CalendarEvent::query()->updateOrCreate(['title' => 'DEV — '.$title], [
            'type' => $type, 'description' => $description,
            'start_date' => $today->copy()->addDays($start)->toDateString(),
            'end_date' => $today->copy()->addDays($end)->toDateString(),
            'repeat_type' => 'none', 'repeat_until' => null, 'is_active' => true, 'priority' => $priority,
        ]);
    }
});
echo 'DEV_CALENDAR_FIXTURES_OK: '.count($fixtures).PHP_EOL;
