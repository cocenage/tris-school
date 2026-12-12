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

it('does not edit a receipt from another Telegram destination', function (): void {
    Http::fakeSequence('api.telegram.org/*')
        ->push(['ok' => true, 'result' => ['message_id' => 801]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 801]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 801]], 200);

    $service = app(DailyFormTelegram::class);
    $service->send('shift_close', 'ShiftCloseReport', 45, 'First chat');
    config(['services.telegram.shift_close_chat_id' => '-1009876543210']);
    $service->send('shift_close', 'ShiftCloseReport', 45, 'Second chat');
    $service->send('shift_close', 'ShiftCloseReport', 45, 'Second chat updated');

    expect(TelegramOutboundOperation::query()->where('method', 'sendMessage')->count())->toBe(2)
        ->and(TelegramOutboundOperation::query()->where('method', 'editMessageText')->sole()->chat_id)->toBe('-1009876543210');

    Http::assertSentCount(3);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/editMessageText')
        && (string) $request['chat_id'] === '-1009876543210'
        && (int) $request['message_id'] === 801);
});

it('does not mark an unrelated chat receipt deleted when message IDs coincide', function (): void {
    Http::fakeSequence('api.telegram.org/*')
        ->push(['ok' => true, 'result' => ['message_id' => 901]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 902]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 901]], 200)
        ->push(['ok' => true, 'result' => true], 200);

    $service = app(DailyFormTelegram::class);
    $service->send('shift_close', 'ShiftCloseReport', 46, str_repeat('A', 3600));
    $other = TelegramOutboundOperation::query()->create([
        'operation_key' => 'unrelated:902',
        'notification_type' => 'shift_close',
        'method' => 'sendMessage',
        'bot' => 'work',
        'source_type' => 'ShiftCloseReport',
        'source_id' => '46',
        'chat_id' => '-1009876543210',
        'message_thread_id' => '77',
        'status' => 'sent',
        'telegram_message_id' => 902,
    ]);

    $service->send('shift_close', 'ShiftCloseReport', 46, 'Short report');

    expect($other->fresh()->status)->toBe('sent')
        ->and(TelegramOutboundOperation::query()->where('method', 'sendMessage')
            ->where('chat_id', '-1001234567890')->where('telegram_message_id', 902)->sole()->status)->toBe('deleted');
    Http::assertSentCount(4);
});

it('retains the last successful edit from a legacy journal key without resending it', function (): void {
    Http::fakeSequence('api.telegram.org/*')
        ->push(['ok' => true, 'result' => ['message_id' => 1001]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 1001]], 200)
        ->push(['ok' => true, 'result' => ['message_id' => 1001]], 200);

    $service = app(DailyFormTelegram::class);
    $service->send('shift_close', 'ShiftCloseReport', 47, 'Original');
    $service->send('shift_close', 'ShiftCloseReport', 47, 'Edited');
    $original = TelegramOutboundOperation::query()->where('method', 'sendMessage')->sole();
    $edit = TelegramOutboundOperation::query()->where('method', 'editMessageText')->sole();

    expect($edit->operation_key)->toContain(':edit:'.$original->id.':');
    $edit->update(['operation_key' => str_replace(':edit:'.$original->id.':', ':edit::', $edit->operation_key)]);

    $service->send('shift_close', 'ShiftCloseReport', 47, 'Edited');
    Http::assertSentCount(2);

    $service->send('shift_close', 'ShiftCloseReport', 47, 'Original');
    Http::assertSentCount(3);
    expect(TelegramOutboundOperation::query()->where('method', 'sendMessage')->count())->toBe(1)
        ->and(TelegramOutboundOperation::query()->where('method', 'editMessageText')->orderByDesc('id')->first()->operation_key)
        ->toContain(':edit:'.$original->id.':');
});
