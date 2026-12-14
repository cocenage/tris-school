<?php

// Execute through artisan tinker --env=mobiledev only.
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
    throw new RuntimeException('Refusing to seed controls outside isolated DEV.');
}

$actor = \App\Models\User::query()->where('email', 'mobile-qa@example.invalid')->firstOrFail();
$fixture = \Illuminate\Support\Facades\DB::transaction(function () use ($actor): array {
    $cleaner = \App\Models\User::query()->firstOrNew(['email' => 'mobile-qa-cleaner@example.invalid']);
    if (! $cleaner->exists) {
        $cleaner->forceFill([
            'name' => 'Демо Клинер', 'role' => 'cleaner', 'status' => 'approved',
            'is_active' => true, 'email_verified_at' => now(),
            'password' => \Illuminate\Support\Str::random(32),
        ])->saveQuietly();
    }
    $apartment = \App\Models\Apartment::query()->firstOrCreate(
        ['code' => 'DEV-FOCUS-NAVIGLI'],
        ['name' => 'Учебная квартира 01', 'address' => 'Демонстрационный объект', 'district' => 'navigli',
            'is_active' => true, 'information_status' => 'published']
    );
    $question = static fn (string $text): array => [
        'question' => $text,
        'answer_type' => 'options',
        'answer_options_scored' => [
            ['value' => 'yes', 'label' => 'Да', 'points' => 1],
            ['value' => 'no', 'label' => 'Нет', 'points' => 0],
        ],
    ];
    $schema = [
        ['title' => 'Вход', 'items' => [$question('Ключи на месте?'), $question('Пол чистый?')]],
        ['title' => 'Кухня', 'items' => [$question('Столешница чистая?'), $question('Раковина чистая?')]],
        ['title' => 'Ванная', 'items' => [$question('Зеркало без разводов?'), $question('Душевая чистая?')]],
    ];
    $control = \App\Models\Control::query()->firstOrCreate(
        ['slug' => 'mobile-dev-recommendations'],
        ['user_id' => $actor->id, 'name' => 'DEV — Контроль рекомендаций', 'main' => $schema, 'is_active' => true]
    );
    return ['control_id' => $control->id, 'cleaner_id' => $cleaner->id, 'apartment_id' => $apartment->id, 'actor_id' => $actor->id];
});
echo json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
echo 'DEV_CONTROL_FIXTURE_OK'.PHP_EOL;
