<?php

use App\Models\ShiftCloseReport;
use App\Models\TelegramOutboundOperation;
use App\Models\User;
use App\Services\RolePreviewContext;
use App\Services\ShiftCloseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

it('saves two separate shift reports and never completes the other supervisor report', function () {
    $original = config('database.default');
    config([
        'database.connections.shift_close_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.default' => 'shift_close_test',
        'shift-close.assignee_ids' => [10, 20],
        'shift-close.day_boundary_hour' => 4,
        'shift-close.start_time' => '20:00',
    ]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 01:52', 'Europe/Rome'));
    try {
        Schema::create('users', fn (Blueprint $table) => $table->id());
        $migration = require database_path('migrations/2026_12_07_220000_create_shift_close_reports_table.php');
        $migration->up();
        DB::table('users')->insert([['id' => 10], ['id' => 20]]);
        $first = (new User)->forceFill(['id' => 10, 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
        $second = (new User)->forceFill(['id' => 20, 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
        $preview = Mockery::mock(RolePreviewContext::class);
        $preview->shouldReceive('assertWritable')->andReturnNull();
        app()->instance(RolePreviewContext::class, $preview);
        $service = new ShiftCloseService;
        $date = '2026-12-06';
        $answers = collect(ShiftCloseService::QUESTIONS)->map(fn ($question) => array_key_first($question[1]))->all();

        expect($service->visible($first, $date, CarbonImmutable::now('Europe/Rome'), true))->toBeTrue();
        $service->save($second, $date, ['extra' => 'none'], [], false);
        $service->save($first, $date, $answers, [], true);
        $service->save($first, $date, ['extra' => 'added'], ['extra' => 'Late stale draft'], false);
        expect(ShiftCloseReport::query()->count())->toBe(2)
            ->and($service->report($first, $date)->submitted_at)->not->toBeNull()
            ->and($service->report($first, $date)->answers['extra'])->toBe('none')
            ->and($service->report($second, $date)->submitted_at)->toBeNull();
        $service->save($second, $date, $answers, [], true);
        expect($service->report($second, $date)->submitted_at)->not->toBeNull();
    } finally {
        CarbonImmutable::setTestNow();
        DB::purge('shift_close_test');
        config(['database.default' => $original]);
    }
});

it('revises the submitted report twice without changing its identity or Telegram message', function () {
    $original = config('database.default');
    config([
        'database.connections.shift_close_edit_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.default' => 'shift_close_edit_test',
        'shift-close.assignee_ids' => [10],
        'shift-close.day_boundary_hour' => 4,
        'shift-close.start_time' => '20:00',
        'services.telegram.bot_token' => 'work-test-token',
        'services.telegram.shift_close_chat_id' => '-1001234567890',
        'services.telegram.shift_close_thread_id' => '77',
        'services.telegram.rich_messages_enabled' => false,
    ]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 01:52', 'Europe/Rome'));
    try {
        Schema::create('users', fn (Blueprint $table) => $table->id());
        (require database_path('migrations/2026_12_07_220000_create_shift_close_reports_table.php'))->up();
        (require database_path('migrations/2026_10_21_000000_create_telegram_outbound_operations_table.php'))->up();
        DB::table('users')->insert(['id' => 10]);

        $author = (new User)->forceFill([
            'id' => 10, 'name' => 'Test supervisor', 'role' => 'supervisor',
            'status' => 'approved', 'is_active' => true,
        ]);
        $preview = Mockery::mock(RolePreviewContext::class);
        $preview->shouldReceive('assertWritable')->andReturnNull();
        app()->instance(RolePreviewContext::class, $preview);
        Http::preventStrayRequests();
        Http::fakeSequence('api.telegram.org/*')
            ->push(['ok' => true, 'result' => ['message_id' => 1201]], 200)
            ->push(['ok' => true, 'result' => ['message_id' => 1201]], 200)
            ->push(['ok' => true, 'result' => ['message_id' => 1201]], 200);

        $service = new ShiftCloseService;
        $date = '2026-12-06';
        $answers = collect(ShiftCloseService::QUESTIONS)->map(fn ($question) => array_key_first($question[1]))->all();
        $first = $service->save($author, $date, $answers, [], true);
        $first->update(['submitted_at' => '2026-12-06 20:00:00']);
        $submittedAt = $first->fresh()->submitted_at->toDateTimeString();

        $answers['extra'] = 'added';
        $second = $service->save($author, $date, $answers, ['extra' => 'First correction'], true);
        $third = $service->save($author, $date, $answers, ['extra' => 'Second correction'], true);

        expect(ShiftCloseReport::query()->count())->toBe(1)
            ->and($second->id)->toBe($first->id)
            ->and($third->id)->toBe($first->id)
            ->and($third->fresh()->submitted_at->toDateTimeString())->toBe($submittedAt)
            ->and($third->fresh()->notes['extra'])->toBe('Second correction')
            ->and(TelegramOutboundOperation::query()->where('method', 'sendMessage')->count())->toBe(1)
            ->and(TelegramOutboundOperation::query()->where('method', 'editMessageText')
                ->where('telegram_message_id', 1201)->where('status', 'edited')->count())->toBe(2);

        Http::assertSentCount(3);
        foreach (['First correction', 'Second correction'] as $correction) {
            Http::assertSent(fn ($request): bool => str_contains($request->url(), '/editMessageText')
                && (int) $request['message_id'] === 1201
                && str_contains((string) $request['text'], $correction));
        }
    } finally {
        CarbonImmutable::setTestNow();
        DB::purge('shift_close_edit_test');
        config(['database.default' => $original]);
    }
});
