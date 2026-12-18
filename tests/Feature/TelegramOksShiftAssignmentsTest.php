<?php

use App\Models\TelegramChat;
use App\Models\TelegramScheduledMessage;
use App\Models\TelegramTopic;
use App\Models\User;
use App\Services\Telegram\TelegramOksShiftAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'app.timezone' => 'Europe/Rome',
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'database.connections.analytics.database' => ':memory:',
        'services.telegram.bot_token' => 'oks-shift-test-token',
        'services.telegram.oks_shift_assignments_enabled' => true,
        'services.telegram.oks_shift_assignments_send_time' => '06:15',
    ]);

    DB::purge('sqlite');
    DB::purge('analytics');

    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_11_27_235900_add_tris_id_to_users_table.php'))->up();
    (require database_path('migrations/2026_09_27_000000_create_telegram_scheduled_messages_tables.php'))->up();

    Schema::connection('analytics')->create('telegram_chats', function (Blueprint $table): void {
        $table->id();
        $table->string('telegram_chat_id')->unique();
        $table->string('title')->nullable();
        $table->string('type')->nullable();
        $table->boolean('is_enabled')->default(true);
        $table->timestamps();
    });

    Schema::connection('analytics')->create('telegram_topics', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('telegram_chat_id');
        $table->string('telegram_thread_id');
        $table->string('title')->nullable();
        $table->boolean('is_enabled')->default(true);
        $table->timestamps();
    });

    (require database_path('migrations/2026_11_10_000001_create_telegram_oks_shift_assignments_tables.php'))->up();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-10 06:00:00', 'Europe/Rome'));
    oksShiftScheduledControlFixture();

    Http::fake(['api.telegram.org/*' => Http::response([
        'ok' => true,
        'result' => ['message_id' => 771],
    ], 200)]);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    DB::purge('sqlite');
    DB::purge('analytics');
});

function oksShiftScheduledControlFixture(): TelegramScheduledMessage
{
    $chat = TelegramChat::query()->create([
        'telegram_chat_id' => '-100000000771',
        'title' => 'Synthetic work chat',
        'type' => 'supergroup',
        'is_enabled' => true,
    ]);
    $topic = TelegramTopic::query()->create([
        'telegram_chat_id' => $chat->getKey(),
        'telegram_thread_id' => '71',
        'title' => 'Synthetic OКС topic',
        'is_enabled' => true,
    ]);

    return TelegramScheduledMessage::query()->create([
        'name' => 'Synthetic schedule check',
        'control_type' => 'schedule_checked',
        'telegram_chat_record_id' => $chat->getKey(),
        'telegram_topic_record_id' => $topic->getKey(),
        'message' => 'Synthetic control',
        'send_time' => '10:00',
        'weekdays' => [1, 2, 3, 4, 5, 6, 7],
        'enabled' => true,
    ]);
}

function oksShiftUser(string $email, array $overrides = []): User
{
    return User::query()->create(array_replace([
        'name' => 'Synthetic '.$email,
        'email' => $email.'@example.invalid',
        'password' => 'test-password',
        'role' => 'admin',
        'status' => 'approved',
        'is_active' => true,
        'telegram_id' => (string) (900000000000 + User::query()->count() + 1),
    ], $overrides));
}

function oksShiftCallback(string $id, User $actor, string $district, string $action, string $argument, int $version, int $messageId = 771): array
{
    $districtCode = [
        'lambrate' => 'la', 'lodi' => 'lo', 'certosa' => 'ce', 'navigli' => 'na', 'como' => 'co',
    ][$district];

    return [
        'id' => $id,
        'from' => ['id' => (int) $actor->telegram_id],
        'message' => [
            'message_id' => $messageId,
            'chat' => ['id' => '-100000000771'],
            'message_thread_id' => 71,
        ],
        'data' => sprintf('oks1:20261110:%s:%s:%s:%d', $districtCode, $action, $argument, $version),
    ];
}

function openOksShift(): string
{
    return app(TelegramOksShiftAssignmentService::class)
        ->openShiftForDate(CarbonImmutable::parse('2026-11-10', 'Europe/Rome'));
}

it('creates one opening message and five unknown district rows for a Rome work date', function (): void {
    expect(openOksShift())->toBe('sent')
        ->and(openOksShift())->toBe('duplicate')
        ->and(DB::table('telegram_oks_shift_days')->count())->toBe(1)
        ->and(DB::table('telegram_oks_shift_districts')->count())->toBe(5)
        ->and(DB::table('telegram_oks_shift_districts')->whereNotNull('cleanings_count')->count())->toBe(0);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['message_thread_id'] === 71
        && str_contains($request['text'], 'Неизвестно'));
});

it('records reassignment history and edits the original opening message', function (): void {
    $admin = oksShiftUser('oks-admin');
    $first = oksShiftUser('oks-first', ['role' => 'cleaner']);
    $second = oksShiftUser('oks-second', ['role' => 'cleaner']);
    openOksShift();
    $service = app(TelegramOksShiftAssignmentService::class);

    expect($service->handleCallback(oksShiftCallback('cb-assign-1', $admin, 'lambrate', 'p', (string) $first->id, 0)))->toBe('assigned')
        ->and($service->handleCallback(oksShiftCallback('cb-assign-2', $admin, 'lambrate', 'p', (string) $second->id, 1)))->toBe('assigned');

    $history = DB::table('telegram_oks_shift_changes')->orderBy('id')->get();
    expect($history)->toHaveCount(2)
        ->and($history[0]->previous_assigned_user_id)->toBeNull()
        ->and((int) $history[0]->assigned_user_id)->toBe($first->id)
        ->and((int) $history[1]->previous_assigned_user_id)->toBe($first->id)
        ->and((int) $history[1]->assigned_user_id)->toBe($second->id)
        ->and(DB::table('telegram_oks_shift_districts')->where('district_key', 'lambrate')->value('assigned_user_id'))->toBe($second->id);

    Http::assertSentCount(3);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText')
        && (int) $request['message_id'] === 771);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage'));
});

it('opens the active approved employee picker on the same opening message', function (): void {
    $admin = oksShiftUser('oks-admin');
    $staff = oksShiftUser('oks-staff', ['role' => 'cleaner']);
    openOksShift();

    expect(app(TelegramOksShiftAssignmentService::class)
        ->handleCallback(oksShiftCallback('cb-open-picker', $admin, 'lambrate', 's', '-', 0)))->toBe('picker');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText')
        && (int) $request['message_id'] === 771
        && collect($request['reply_markup']['inline_keyboard'] ?? [])->flatten(1)
            ->contains(fn (array $button): bool => $button['callback_data'] === "oks1:20261110:la:p:{$staff->id}:0"));
});

it('allows one approved employee to be assigned to more than one district', function (): void {
    $admin = oksShiftUser('oks-admin');
    $staff = oksShiftUser('oks-staff', ['role' => 'cleaner']);
    openOksShift();
    $service = app(TelegramOksShiftAssignmentService::class);

    expect($service->handleCallback(oksShiftCallback('cb-multi-1', $admin, 'lambrate', 'p', (string) $staff->id, 0)))->toBe('assigned')
        ->and($service->handleCallback(oksShiftCallback('cb-multi-2', $admin, 'lodi', 'p', (string) $staff->id, 1)))->toBe('assigned')
        ->and(DB::table('telegram_oks_shift_districts')->where('assigned_user_id', $staff->id)->count())->toBe(2);
});

it('rejects non-admins, inactive or unapproved staff, and stale competing callbacks', function (): void {
    $admin = oksShiftUser('oks-admin');
    $supervisor = oksShiftUser('oks-supervisor', ['role' => 'supervisor']);
    $inactive = oksShiftUser('oks-inactive', ['role' => 'cleaner', 'is_active' => false]);
    $approvedStaff = oksShiftUser('oks-approved', ['role' => 'cleaner']);
    $pending = oksShiftUser('oks-pending', ['role' => 'cleaner', 'status' => 'pending']);
    openOksShift();
    $service = app(TelegramOksShiftAssignmentService::class);

    expect($service->handleCallback(oksShiftCallback('cb-denied', $supervisor, 'lambrate', 'p', (string) $pending->id, 0)))->toBe('forbidden')
        ->and($service->handleCallback(oksShiftCallback('cb-invalid', $admin, 'lambrate', 'p', (string) $inactive->id, 0)))->toBe('invalid_candidate')
        ->and($service->handleCallback(oksShiftCallback('cb-valid-first', $admin, 'lambrate', 'p', (string) $approvedStaff->id, 0)))->toBe('assigned')
        ->and($service->handleCallback(oksShiftCallback('cb-stale', $admin, 'lambrate', 'p', (string) $inactive->id, 0)))->toBe('stale')
        ->and(DB::table('telegram_oks_shift_changes')->count())->toBe(1);
});

it('is idempotent for repeated callback ids and rejects a competing stale version', function (): void {
    $admin = oksShiftUser('oks-admin');
    $staff = oksShiftUser('oks-staff', ['role' => 'cleaner']);
    openOksShift();
    $service = app(TelegramOksShiftAssignmentService::class);
    $callback = oksShiftCallback('cb-idempotent', $admin, 'como', 'p', (string) $staff->id, 0);

    expect($service->handleCallback($callback))->toBe('assigned')
        ->and($service->handleCallback($callback))->toBe('duplicate')
        ->and($service->handleCallback(oksShiftCallback('cb-competing', $admin, 'como', 'z', '-', 0)))->toBe('stale')
        ->and(DB::table('telegram_oks_shift_changes')->count())->toBe(1);
});

it('distinguishes unknown cleaning counts from zero and gates all new actions', function (): void {
    $admin = oksShiftUser('oks-admin');
    expect(openOksShift())->toBe('sent');
    $service = app(TelegramOksShiftAssignmentService::class);
    $district = DB::table('telegram_oks_shift_districts')->where('district_key', 'navigli')->first();
    expect($district->cleanings_count)->toBeNull();

    expect($service->handleCallback(oksShiftCallback('cb-no-cleanings', $admin, 'navigli', 'z', '-', 0)))->toBe('updated')
        ->and(DB::table('telegram_oks_shift_districts')->where('district_key', 'navigli')->value('cleanings_count'))->toBe(0);

    config(['services.telegram.oks_shift_assignments_enabled' => false]);
    expect($service->handleCallback(oksShiftCallback('cb-flag-off', $admin, 'como', 'p', (string) $admin->id, 1)))->toBe('disabled')
        ->and(DB::table('telegram_oks_shift_districts')->where('district_key', 'como')->value('assigned_user_id'))->toBeNull();
});

it('accepts a manual cleaning count only from the admin who opened the count prompt', function (): void {
    $admin = oksShiftUser('oks-admin');
    $otherAdmin = oksShiftUser('oks-other-admin');
    openOksShift();
    $service = app(TelegramOksShiftAssignmentService::class);

    expect($service->handleCallback(oksShiftCallback('cb-count-prompt', $admin, 'lodi', 'c', '-', 0)))->toBe('updated')
        ->and($service->handleTextReply([
            'from' => ['id' => (int) $otherAdmin->telegram_id],
            'chat' => ['id' => '-100000000771'],
            'message_thread_id' => 71,
            'message_id' => 901,
            'reply_to_message' => ['message_id' => 771],
            'text' => '4',
        ]))->toBe('forbidden')
        ->and($service->handleTextReply([
            'from' => ['id' => (int) $admin->telegram_id],
            'chat' => ['id' => '-100000000771'],
            'message_thread_id' => 71,
            'message_id' => 902,
            'reply_to_message' => ['message_id' => 771],
            'text' => '4',
        ]))->toBe('updated')
        ->and(DB::table('telegram_oks_shift_districts')->where('district_key', 'lodi')->value('cleanings_count'))->toBe(4)
        ->and(DB::table('telegram_oks_shift_changes')->where('event', 'cleanings_count_set')->count())->toBe(1)
        ->and(DB::table('telegram_oks_shift_changes')->where('event', 'cleanings_count_set')->value('source_telegram_message_id'))->toBe(902);
});

it('does not create or send an opening message while the feature flag is off', function (): void {
    config(['services.telegram.oks_shift_assignments_enabled' => false]);

    expect(openOksShift())->toBe('disabled')
        ->and(DB::table('telegram_oks_shift_days')->count())->toBe(0);

    Http::assertNothingSent();
});

it('does not retry an opening message after an uncertain Telegram outcome', function (): void {
    $attempts = 0;
    Http::fake(['api.telegram.org/*' => function () use (&$attempts): never {
        $attempts++;
        throw new Illuminate\Http\Client\ConnectionException('synthetic timeout');
    }]);

    expect(openOksShift())->toBe('uncertain')
        ->and(openOksShift())->toBe('duplicate')
        ->and(DB::table('telegram_oks_shift_days')->value('delivery_status'))->toBe('uncertain');

    expect($attempts)->toBe(1);
});
