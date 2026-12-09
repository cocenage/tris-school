<?php

use App\Models\TelegramOutboundOperation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::dropIfExists('telegram_outbound_operations');
    (require database_path('migrations/2026_10_21_000000_create_telegram_outbound_operations_table.php'))->up();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 08:15', 'Europe/Rome'));
    config([
        'services.telegram.morning_recovery_from' => null,
        'services.telegram.analytics_bot_token' => 'test-only',
        'services.telegram.digest_districts' => collect(['navigli', 'lodi', 'lambrate', 'como', 'certosa'])
            ->mapWithKeys(fn ($key) => [$key => ['label' => $key, 'chat_id' => 'test-'.$key, 'duty_thread_id' => '11', 'latitude' => 45.45, 'longitude' => 9.17]])->all(),
    ]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Schema::dropIfExists('telegram_outbound_operations');
});

it('previews only missing and never attempted operations', function () {
    foreach (['lodi' => 'sent', 'como' => 'uncertain', 'certosa' => 'pending', 'lambrate' => 'expected'] as $district => $status) {
        TelegramOutboundOperation::query()->create([
            'operation_key' => 'morning_digest:2026-12-10:'.$district,
            'notification_type' => 'morning_digest', 'method' => 'sendMessage', 'bot' => 'analytics',
            'status' => $status, 'attempts' => $status === 'expected' ? 0 : 1,
        ]);
    }

    $this->artisan('mobility:digest-recover')
        ->expectsOutput('navigli: eligible')
        ->expectsOutput('lodi: blocked (existing delivery record)')
        ->expectsOutput('lambrate: eligible')
        ->expectsOutput('como: blocked (existing delivery record)')
        ->expectsOutput('certosa: blocked (existing delivery record)')
        ->assertSuccessful();
    expect(TelegramOutboundOperation::query()->count())->toBe(4);
});

it('refuses automatic recovery without an explicit rollout date', function () {
    $this->artisan('mobility:digest-recover', ['--apply' => true])
        ->expectsOutput('Morning recovery is not armed or the bot is not configured.')
        ->assertFailed();
    expect(TelegramOutboundOperation::query()->count())->toBe(0);
});

it('does not recover a morning digest late in the day', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 13:00', 'Europe/Rome'));
    config(['services.telegram.morning_recovery_from' => '2026-12-10']);
    $this->artisan('mobility:digest-recover', ['--apply' => true])
        ->expectsOutput('Outside morning recovery window (08:10–09:00 Europe/Rome).')
        ->assertSuccessful();
    expect(TelegramOutboundOperation::query()->count())->toBe(0);
});
