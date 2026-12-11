<?php

use App\Models\TelegramOutboundOperation;
use App\Services\Telegram\DailyFormTelegram;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::dropIfExists('telegram_outbound_operations');
    (require database_path('migrations/2026_10_21_000000_create_telegram_outbound_operations_table.php'))->up();
    config([
        'services.telegram.bot_token' => 'work-test-token',
        'services.telegram.shift_close_chat_id' => '-1001234567890',
        'services.telegram.shift_close_thread_id' => '77',
        'services.telegram.rich_messages_enabled' => false,
    ]);
});

afterEach(function (): void {
    Schema::dropIfExists('telegram_outbound_operations');
});

it('edits the published report and deletes obsolete continuation messages instead of posting duplicates', function (): void {
    Http::fakeSequence('api.telegram.org/*')
        ->push(['ok' => true, 'result' => ['message_id' => 501]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 502]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 501]], 200)
        ->push(['ok' => true, 'result' => true], 200);

    $service = app(DailyFormTelegram::class);
    $longReport = str_repeat('A', 3600);

    $service->send('shift_close', 'ShiftCloseReport', 42, $longReport);
    expect(TelegramOutboundOperation::query()->where('method', 'sendMessage')->count())->toBe(2);

    $service->send('shift_close', 'ShiftCloseReport', 42, 'Updated report');

    expect(TelegramOutboundOperation::query()->where('method', 'sendMessage')->count())->toBe(2)
        ->and(TelegramOutboundOperation::query()->where('method', 'editMessageText')->sole()->status)->toBe('edited')
        ->and(TelegramOutboundOperation::query()->where('method', 'deleteMessage')->sole()->status)->toBe('deleted')
        ->and(TelegramOutboundOperation::query()->where('telegram_message_id', 502)->sole()->status)->toBe('deleted')
        ->and(TelegramOutboundOperation::query()->where('method', 'editMessageText')->sole()->telegram_message_id)->toBe(501);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/editMessageText')
        && (int) $request['message_id'] === 501
        && $request['text'] === '<b>Updated report</b>');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/deleteMessage')
        && (int) $request['message_id'] === 502);
});

it('does not send the same report twice when its content has not changed', function (): void {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 601]], 200)]);

    $service = app(DailyFormTelegram::class);
    $service->send('shift_close', 'ShiftCloseReport', 43, 'Same report');
    $service->send('shift_close', 'ShiftCloseReport', 43, 'Same report');

    expect(TelegramOutboundOperation::query()->count())->toBe(1)
        ->and(TelegramOutboundOperation::query()->sole()->telegram_message_id)->toBe(601);
});

it('can revert a published report and edit it again without posting new messages', function (): void {
    Http::fakeSequence('api.telegram.org/*')
        ->push(['ok' => true, 'result' => ['message_id' => 701]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 701]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 701]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 701]], 200);

    $service = app(DailyFormTelegram::class);
    $service->send('shift_close', 'ShiftCloseReport', 44, 'Original');
    $service->send('shift_close', 'ShiftCloseReport', 44, 'Changed');
    $service->send('shift_close', 'ShiftCloseReport', 44, 'Original');
    $service->send('shift_close', 'ShiftCloseReport', 44, 'Changed');

    expect(TelegramOutboundOperation::query()->where('method', 'sendMessage')->count())->toBe(1)
        ->and(TelegramOutboundOperation::query()->where('method', 'editMessageText')->count())->toBe(3);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/editMessageText')
        && (int) $request['message_id'] === 701
        && $request['text'] === '<b>Changed</b>');
});
