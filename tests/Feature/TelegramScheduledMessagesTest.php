<?php

use App\Filament\Resources\TelegramScheduledMessages\Pages\CreateTelegramScheduledMessage;
use App\Filament\Resources\TelegramScheduledMessages\TelegramScheduledMessageResource;
use App\Jobs\DeliverScheduledControlFollowup;
use App\Jobs\DeliverScheduledTelegramMessage;
use App\Jobs\RecoverOksDelivery;
use App\Jobs\RefreshTelegramOksCard;
use App\Jobs\RefreshTelegramOksOpening;
use App\Jobs\RefreshTelegramWorkControlMessage;
use App\Models\ShiftDuty;
use App\Models\TelegramChat;
use App\Models\TelegramMessage;
use App\Models\TelegramScheduledMessage;
use App\Models\TelegramScheduledMessageDelivery;
use App\Models\TelegramTopic;
use App\Models\User;
use App\Services\Telegram\OksControlSchedule;
use App\Services\Telegram\ScheduledControlTypes;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramDestinationCatalog;
use App\Services\Telegram\TelegramOksControlCards;
use App\Services\Telegram\TelegramScheduledControlFollowupService;
use App\Services\Telegram\TelegramScheduledControlResponseService;
use App\Services\Telegram\TelegramScheduledControlSummaryBuilder;
use App\Services\Telegram\TelegramScheduledControlSummaryRichFormatter;
use Carbon\Carbon;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Schema as FilamentSchema;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Mockery\MockInterface;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'app.timezone' => 'Europe/Rome',
        'queue.default' => 'database',
        'services.telegram.main_bot_auto_replies_enabled' => false,
        // Existing tests assert synchronous Telegram edits; the fast queue path is tested separately.
        'services.telegram.work_fast_callbacks_enabled' => false,
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'database.connections.analytics.database' => ':memory:',
    ]);

    DB::purge('sqlite');
    DB::purge('analytics');

    $migration = require base_path('database/migrations/2026_09_27_000000_create_telegram_scheduled_messages_tables.php');
    $migration->up();
    (require base_path('database/migrations/2026_10_01_020000_create_scheduled_control_response_tables.php'))->up();
    (require base_path('database/migrations/2026_10_18_000000_add_district_answers_to_scheduled_controls.php'))->up();
    (require database_path('migrations/2026_10_27_000000_add_scheduled_control_followups.php'))->up();
    (require database_path('migrations/2026_11_01_000000_add_sequential_check_state_to_scheduled_deliveries.php'))->up();
    $queueMigration = require base_path('database/migrations/0001_01_01_000002_create_jobs_table.php');
    $queueMigration->up();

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
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->boolean('is_enabled')->default(true);
        $table->timestamps();
    });

    Carbon::setTestNow(Carbon::parse('2026-09-28 11:00:20', 'Europe/Rome'));
});

afterEach(function (): void {
    Carbon::setTestNow();
    DB::purge('sqlite');
    DB::purge('analytics');
});

function makeScheduledTelegramMessage(array $overrides = []): TelegramScheduledMessage
{
    $chat = TelegramChat::query()->firstOrCreate(
        ['telegram_chat_id' => '-100000000001'],
        ['title' => 'Test work chat', 'type' => 'supergroup', 'is_enabled' => true],
    );
    $topic = TelegramTopic::query()->firstOrCreate(
        ['telegram_chat_id' => $chat->getKey(), 'telegram_thread_id' => '42'],
        ['title' => 'Test topic', 'is_enabled' => true],
    );

    return TelegramScheduledMessage::query()->create(array_replace([
        'name' => 'Test control',
        'control_type' => 'first_cleanings_started',
        'telegram_chat_record_id' => $chat->getKey(),
        'telegram_topic_record_id' => $topic->getKey(),
        'message' => '🔴 Проверка уборок',
        'send_time' => '11:00:00',
        'weekdays' => [1],
        'enabled' => true,
    ], $overrides));
}

it('queues one HTML OKS opening in the existing control topic and saves assignments from the Work webhook', function (): void {
    (require database_path('migrations/2026_10_03_000000_allow_replyless_scheduled_control_responses.php'))->up();
    (require database_path('migrations/2026_10_14_000000_support_scheduled_control_button_responses.php'))->up();
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });
    (require database_path('migrations/2026_11_15_000000_create_shift_duties_table.php'))->up();
    config([
        'services.telegram.bot_token' => 'test-work',
        'services.telegram.work_webhook_secret' => 'test-opening',
        'services.telegram.rich_messages_enabled' => true,
        'services.telegram.oks_shift_opening_time' => '09:00',
    ]);
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:00:20', 'Europe/Rome'));
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    $admin = DB::table('users')->insertGetId(['name' => 'Админ', 'role' => 'admin', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '101']);
    $supervisor = DB::table('users')->insertGetId(['name' => 'Дежурный', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '102']);
    Queue::fake();
    Http::fake(function ($request) {
        if (str_ends_with($request->url(), '/sendRichMessage')) {
            throw new ConnectionException('Rich endpoint connection failed');
        }

        $opening = str_contains((string) ($request['text'] ?? ''), 'Открытие смены');

        return Http::response(['ok' => true, 'result' => ['message_id' => $opening ? 123 : 124]]);
    });

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $delivery = TelegramScheduledMessageDelivery::sole();
    expect($delivery->control_type)->toBe('oks_shift_opening')
        ->and($delivery->scheduled_message_id)->toBe($anchor->id)
        ->and($delivery->message_thread_id)->toBe('42');
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
    (new DeliverScheduledTelegramMessage($delivery->id, now()->toImmutable()->addHour()))->handle(app(TelegramBotService::class));
    (new DeliverScheduledTelegramMessage($delivery->id, now()->toImmutable()->addHour()))->handle(app(TelegramBotService::class));
    Http::assertSentCount(1);
    $sent = Http::recorded()->sole()[0];
    expect($sent->url())->toEndWith('/sendMessage')
        ->and($sent['message_thread_id'])->toBe(42)
        ->and($sent['parse_mode'])->toBe('HTML')
        ->and($sent['text'])->toContain('Открытие смены')
        ->and($delivery->refresh()->status)->toBe('sent');

    $click = function (string $action, int $actor = 101, int $thread = 42) use ($delivery): void {
        static $id = 0;
        $this->postJson('/telegram/work-webhook/test-opening', ['callback_query' => [
            'id' => (string) ++$id, 'from' => ['id' => $actor, 'is_bot' => false],
            'data' => 'oks:'.$delivery->id.':'.$action,
            'message' => ['message_id' => 123, 'message_thread_id' => $thread, 'chat' => ['id' => -100000000001, 'type' => 'supergroup']],
        ]])->assertOk();
    };
    $click('nav:0');
    $click('set:navigli:'.$supervisor, 102);
    $click('set:navigli:'.$supervisor, 101, 44);
    expect($delivery->refresh()->sequence_context['opening_draft'] ?? [])->toBe([]);
    $click('set:navigli:'.$supervisor);
    $click('save');
    expect(ShiftDuty::count())->toBe(0);
    foreach (['lambrate', 'lodi', 'certosa', 'como'] as $district) {
        $click('set:'.$district.':0');
    }
    $click('save');
    $click('save');
    expect(ShiftDuty::sole()->user_id)->toBe($supervisor)
        ->and($delivery->refresh()->sequence_context['opening_confirmed_by'])->toBe($admin)
        ->and($delivery->sequence_context['opening_active_districts'])->toBe(['navigli']);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText') && $request['message_id'] === 123
        && ($request['parse_mode'] ?? null) === 'HTML'
        && str_contains((string) ($request['text'] ?? ''), 'Назначения сохранены'));

    Carbon::setTestNow(Carbon::parse('2026-09-28 09:30:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $control = TelegramScheduledMessageDelivery::query()->where('control_type', 'schedule_checked')->sole();
    (new DeliverScheduledTelegramMessage($control->id, now()->toImmutable()->addHour()))->handle(app(TelegramBotService::class));
    expect($control->refresh()->status)->toBe('sent')
        ->and($control->sequence_context['oks_assignments'])->toBe(['navigli' => $supervisor]);
    $controlSend = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
        && ! str_contains((string) ($request['text'] ?? ''), 'Открытие смены'))->sole()[0];
    $buttons = collect($controlSend['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
    expect($buttons)->toBe(['sc:'.$control->id.':navigli:yes', 'sc:'.$control->id.':navigli:no']);

    foreach ([['navigli', 101], ['como', 102], ['navigli', 102]] as $index => [$district, $actor]) {
        $this->postJson('/telegram/work-webhook/test-opening', ['callback_query' => [
            'id' => 'control-'.$index, 'from' => ['id' => $actor, 'is_bot' => false],
            'data' => 'sc:'.$control->id.':'.$district.':yes',
            'message' => ['message_id' => 124, 'message_thread_id' => 42, 'chat' => ['id' => -100000000001, 'type' => 'supergroup']],
        ]])->assertOk()->assertJsonPath('callback_status', $index === 2 ? 'saved' : 'unmatched');
    }
    $answer = $control->responses()->sole();
    expect($answer->user_id)->toBe($supervisor)->and($answer->district_key)->toBe('navigli');

    $replies = app(TelegramScheduledControlResponseService::class);
    $stored = new TelegramMessage;
    $stored->id = 1;
    $stored->setRelation('telegramUser', null);
    $reply = [
        'message_id' => 125, 'message_thread_id' => 42, 'chat' => ['id' => -100000000001, 'type' => 'supergroup'],
        'from' => ['id' => 101], 'reply_to_message' => ['message_id' => 124], 'date' => now()->timestamp,
        'text' => "Navigli: Нет\nComo: Нет",
    ];
    expect($replies->capture($stored, $reply))->toBeNull();
    $reply['from']['id'] = 102;
    expect($replies->capture($stored, $reply))->toBeNull();
    $reply['text'] = 'Да';
    $textAnswer = $replies->capture($stored, $reply);
    expect($textAnswer?->user_id)->toBe($supervisor)->and($textAnswer?->district_key)->toBe('navigli');
});

it('reserves one due occurrence and queues it without calling Telegram in the command', function (): void {
    makeScheduledTelegramMessage();
    Queue::fake();
    $this->mock(TelegramBotService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('sendScheduledMessage'));

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 1; queued: 1; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    $delivery = TelegramScheduledMessageDelivery::query()->sole();
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, fn (DeliverScheduledTelegramMessage $job): bool => $job->deliveryId === $delivery->id);

    expect($delivery->toArray())
        ->toMatchArray([
            'control_type' => 'first_cleanings_started',
            'chat_id' => '-100000000001',
            'message_thread_id' => '42',
            'telegram_message_id' => null,
            'status' => 'pending',
        ]);
});

it('does not send a future, disabled, or wrong-weekday message', function (): void {
    makeScheduledTelegramMessage(['name' => 'Future', 'send_time' => '12:00:00']);
    makeScheduledTelegramMessage(['name' => 'Disabled', 'enabled' => false]);
    makeScheduledTelegramMessage(['name' => 'Wrong weekday', 'weekdays' => [2]]);
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 0; queued: 0; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('respects configured weekdays when the message is due at the current minute', function (): void {
    makeScheduledTelegramMessage(['weekdays' => [2]]);
    Carbon::setTestNow(Carbon::parse('2026-09-29 11:00:20', 'Europe/Rome'));
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('queued: 1')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->sole()->status)->toBe('pending');
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
});

it('uses the configured second-cleaning time and never schedules closing payments by time', function (): void {
    makeScheduledTelegramMessage([
        'control_type' => ScheduledControlTypes::CLOSING_CLEANINGS,
        'name' => 'All cleanings finished', 'send_time' => '17:30:00', 'weekdays' => [1],
    ]);
    makeScheduledTelegramMessage([
        'control_type' => ScheduledControlTypes::SECOND_CLEANINGS_FINISHING,
        'name' => 'Second cleanings finishing', 'send_time' => '14:00:00', 'weekdays' => [1],
    ]);
    makeScheduledTelegramMessage([
        'control_type' => ScheduledControlTypes::CLOSING_PAYMENTS,
        'name' => 'All extra payments completed', 'send_time' => '18:00:00', 'weekdays' => [1],
    ]);
    Queue::fake();

    Carbon::setTestNow(Carbon::parse('2026-09-28 13:59:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 0; queued: 0; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();

    Carbon::setTestNow(Carbon::parse('2026-09-28 14:00:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 1; queued: 1; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    $secondCleaning = TelegramScheduledMessageDelivery::query()->sole();
    expect($secondCleaning->control_type)->toBe(ScheduledControlTypes::SECOND_CLEANINGS_FINISHING)
        ->and($secondCleaning->scheduled_for->format('Y-m-d H:i:s'))->toBe('2026-09-28 14:00:00');

    Carbon::setTestNow(Carbon::parse('2026-09-28 14:02:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 1; queued: 0; failed: 0; duplicate: 1')
        ->assertExitCode(0);

    Carbon::setTestNow(Carbon::parse('2026-09-28 17:30:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 1; queued: 1; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    Carbon::setTestNow(Carbon::parse('2026-09-28 18:00:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 0; queued: 0; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    Carbon::setTestNow(Carbon::parse('2026-09-28 19:00:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 0; queued: 0; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->pluck('control_type')->all())
        ->toBe([ScheduledControlTypes::SECOND_CLEANINGS_FINISHING, ScheduledControlTypes::CLOSING_CLEANINGS])
        ->and(TelegramScheduledMessageDelivery::query()->where('control_type', ScheduledControlTypes::CLOSING_PAYMENTS)->count())->toBe(0);
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 2);
});

it('applies the selected weekday to the configured second-cleaning time', function (): void {
    makeScheduledTelegramMessage([
        'control_type' => ScheduledControlTypes::SECOND_CLEANINGS_FINISHING,
        'send_time' => '14:00:00',
        'weekdays' => [2],
    ]);
    Queue::fake();

    Carbon::setTestNow(Carbon::parse('2026-09-28 14:00:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 0; queued: 0; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    Carbon::setTestNow(Carbon::parse('2026-09-29 14:00:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 1; queued: 1; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->sole()->scheduled_for->format('Y-m-d H:i:s'))
        ->toBe('2026-09-29 14:00:00');
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
});

it('keeps a configured local delivery time across Europe Rome daylight saving transitions', function (string $date, string $offset): void {
    makeScheduledTelegramMessage([
        'control_type' => ScheduledControlTypes::SECOND_CLEANINGS_FINISHING,
        'send_time' => '14:00:00',
        'weekdays' => [7],
    ]);
    Carbon::setTestNow(Carbon::parse($date.' 14:00:20', 'Europe/Rome'));
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 1; queued: 1; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    $delivery = TelegramScheduledMessageDelivery::query()->sole();
    $scheduledAt = Carbon::parse($delivery->getRawOriginal('scheduled_for'), 'Europe/Rome');

    expect($scheduledAt->format('Y-m-d H:i:s'))->toBe($date.' 14:00:00')
        ->and($scheduledAt->format('P'))->toBe($offset);
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
})->with([
    'spring clock change' => ['2026-03-29', '+02:00'],
    'autumn clock change' => ['2026-10-25', '+01:00'],
]);

it('adds five district answer rows to a control and no buttons to an informational message', function (): void {
    makeScheduledTelegramMessage([
        'control_type' => ScheduledControlTypes::CLOSING_CLEANINGS,
        'message' => 'All cleanings finished?', 'send_time' => '19:00:00', 'weekdays' => [1],
    ]);
    makeScheduledTelegramMessage([
        'control_type' => 'reminder',
        'send_time' => '19:00:00', 'weekdays' => [1],
    ]);
    Carbon::setTestNow(Carbon::parse('2026-09-28 19:00:20', 'Europe/Rome'));
    Queue::fake();
    config(['services.telegram.bot_token' => 'work-test-token', 'services.telegram.scheduled_bot_token' => 'scheduled-test-token']);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 5690]], 200)]);

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    foreach (Queue::pushed(DeliverScheduledTelegramMessage::class) as $job) {
        $job->handle(app(TelegramBotService::class));
    }

    $requests = Http::recorded()->pluck(0)->values();
    $closingRequest = $requests->first(fn ($request): bool => data_get($request->data(), 'reply_markup.inline_keyboard.0.0.text') === 'Lambrate · ✅ Да');
    $ordinaryRequest = $requests->first(fn ($request): bool => data_get($request->data(), 'text') === '🔴 Проверка уборок');

    expect($closingRequest)->not->toBeNull()
        ->and(data_get($closingRequest->data(), 'reply_markup.inline_keyboard.0.1.text'))->toBe('Lambrate · ❌ Нет')
        ->and(data_get($closingRequest->data(), 'reply_markup.inline_keyboard.0.0.callback_data'))->toBe('sc:'.TelegramScheduledMessageDelivery::query()->where('control_type', ScheduledControlTypes::CLOSING_CLEANINGS)->value('id').':lambrate:yes')
        ->and(count(data_get($closingRequest->data(), 'reply_markup.inline_keyboard')))->toBe(5)
        ->and(data_get($ordinaryRequest?->data() ?? [], 'reply_markup'))->toBeNull();
});

it('does not attempt the same scheduled occurrence twice', function (): void {
    makeScheduledTelegramMessage(['send_time' => '10:59:00']);
    Queue::fake();
    config(['services.telegram.bot_token' => 'work-test-token', 'services.telegram.scheduled_bot_token' => 'scheduled-test-token']);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 5680]], 200)]);

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $job = Queue::pushed(DeliverScheduledTelegramMessage::class)->sole();
    $job->handle(app(TelegramBotService::class));
    $job->handle(app(TelegramBotService::class));
    Carbon::setTestNow(Carbon::parse('2026-09-28 11:01:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('duplicate: 1')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->count())->toBe(1)
        ->and(TelegramScheduledMessageDelivery::query()->sole()->status)->toBe('sent');
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
    Http::assertSentCount(1);
});

it('retries a connection exception and marks the same delivery sent on a later attempt', function (): void {
    makeScheduledTelegramMessage();
    config(['services.telegram.bot_token' => 'work-test-token', 'services.telegram.scheduled_bot_token' => 'scheduled-test-token']);
    config(['queue.connections.database.connection' => 'sqlite']);
    $attempt = 0;
    Http::fake(function () use (&$attempt) {
        $attempt++;

        if ($attempt === 1) {
            throw new ConnectionException('Temporary network failure');
        }

        return Http::response(['ok' => true, 'result' => ['message_id' => 5685]], 200);
    });

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $delivery = TelegramScheduledMessageDelivery::query()->sole();
    $deliveryId = $delivery->id;

    expect(DB::table('jobs')->count())->toBe(1);
    $payload = json_decode((string) DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    $queuedJob = unserialize($payload['data']['command']);
    expect($queuedJob)->toBeInstanceOf(DeliverScheduledTelegramMessage::class)
        ->and($queuedJob->deliveryId)->toBe($deliveryId)
        ->and($queuedJob->tries)->toBe(8)
        ->and($queuedJob->backoff())->toBe([30, 60, 120, 300, 600, 600, 600])
        ->and($queuedJob->retryUntilAt->equalTo($delivery->scheduled_for->copy()->addHour()))->toBeTrue();

    $workerOptions = [
        'connection' => 'database',
        '--queue' => 'default',
        '--once' => true,
        '--tries' => 8,
        '--timeout' => 30,
        '--sleep' => 0,
    ];
    $this->artisan('queue:work', $workerOptions)->assertExitCode(0);

    expect($delivery->fresh()->toArray())->toMatchArray([
        'status' => 'retrying',
        'failure_reason' => 'connection_exception',
    ]);
    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('attempts'))->toBe(1);

    Carbon::setTestNow(Carbon::parse('2026-09-28 11:00:51', 'Europe/Rome'));
    $this->artisan('queue:work', $workerOptions)->assertExitCode(0);
    $delivery->refresh();

    expect($delivery->status)->toBe('sent')
        ->and($delivery->telegram_message_id)->toBe(5685)
        ->and($delivery->sent_at)->not->toBeNull()
        ->and($delivery->id)->toBe($deliveryId);
    expect($attempt)->toBe(2);
    expect(DB::table('jobs')->count())->toBe(0);
    Http::assertSentCount(1);
});

it('retries transient Telegram server responses and completes the original delivery later', function (): void {
    makeScheduledTelegramMessage();
    Queue::fake();
    config(['services.telegram.bot_token' => 'work-test-token', 'services.telegram.scheduled_bot_token' => 'scheduled-test-token']);
    Http::fakeSequence()
        ->push(['ok' => false], 503)
        ->push(['ok' => true, 'result' => ['message_id' => 5686]], 200);

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $job = Queue::pushed(DeliverScheduledTelegramMessage::class)->sole();
    $delivery = TelegramScheduledMessageDelivery::query()->sole();

    expect(fn () => $job->handle(app(TelegramBotService::class)))->toThrow(RequestException::class);
    expect($delivery->fresh()->toArray())->toMatchArray([
        'status' => 'retrying',
        'failure_reason' => 'telegram_http_503',
    ]);

    $job->handle(app(TelegramBotService::class));

    expect($delivery->fresh()->status)->toBe('sent')
        ->and($delivery->fresh()->telegram_message_id)->toBe(5686);
    Http::assertSentCount(2);
});

it('records a retryable error as final when the queue retry policy is exhausted', function (): void {
    makeScheduledTelegramMessage();
    Queue::fake();
    config(['services.telegram.bot_token' => 'work-test-token', 'services.telegram.scheduled_bot_token' => 'scheduled-test-token']);
    Http::fake(['*' => Http::response(['ok' => false], 503)]);

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $job = Queue::pushed(DeliverScheduledTelegramMessage::class)->sole();
    $delivery = TelegramScheduledMessageDelivery::query()->sole();
    $failure = null;

    try {
        $job->handle(app(TelegramBotService::class));
    } catch (RequestException $exception) {
        $failure = $exception;
    }

    expect($failure)->toBeInstanceOf(RequestException::class);
    $job->failed($failure);

    expect($delivery->fresh()->toArray())->toMatchArray([
        'status' => 'failed',
        'failure_reason' => 'telegram_http_503',
    ]);
});

it('marks a permanent Telegram 4xx failed and does not retry it', function (): void {
    makeScheduledTelegramMessage();
    Queue::fake();
    config(['services.telegram.bot_token' => 'work-test-token', 'services.telegram.scheduled_bot_token' => 'scheduled-test-token']);
    Http::fake(['*' => Http::response(['ok' => false], 403)]);

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $job = Queue::pushed(DeliverScheduledTelegramMessage::class)->sole();
    $delivery = TelegramScheduledMessageDelivery::query()->sole();
    $job->handle(app(TelegramBotService::class));
    $job->handle(app(TelegramBotService::class));

    expect($delivery->fresh()->status)->toBe('failed')
        ->and($delivery->fresh()->failure_reason)->toBe('telegram_http_403');
    Http::assertSentCount(1);
});

it('allows the next day occurrence after a successful previous day send', function (): void {
    makeScheduledTelegramMessage(['weekdays' => [1, 2]]);
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    Carbon::setTestNow(Carbon::parse('2026-09-29 11:00:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->count())->toBe(2)
        ->and(TelegramScheduledMessageDelivery::query()->where('status', 'pending')->count())->toBe(2);
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 2);
});

it('supports different semantic message types through the same sender and continues after a failure', function (): void {
    makeScheduledTelegramMessage(['name' => 'First']);
    makeScheduledTelegramMessage(['name' => 'Second', 'control_type' => 'reminder']);
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->where('status', 'pending')->count())->toBe(2)
        ->and(TelegramScheduledMessageDelivery::query()->where('control_type', 'reminder')->exists())->toBeTrue();
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 2);
});

it('performs no Telegram actions when no messages are due', function (): void {
    makeScheduledTelegramMessage(['send_time' => '10:00:00']);
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 0; queued: 0; failed: 0; duplicate: 0')
        ->assertExitCode(0);
    Queue::assertNothingPushed();
});

it('uses the dedicated scheduled bot token while Academy messages keep their existing token', function (): void {
    config([
        'services.telegram.bot_token' => 'academy-test-token',
        'services.telegram.scheduled_bot_token' => 'scheduled-test-token',
    ]);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200)]);

    $bot = app(TelegramBotService::class);
    expect($bot->sendScheduledMessage('-100000000001', 'Scheduled check', '42'))->toBe(901)
        ->and($bot->sendMessage('-100000000001', 'Academy notification', '42'))->toBe(901);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/botscheduled-test-token/sendMessage')
        && $request['text'] === 'Scheduled check');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/botacademy-test-token/sendMessage')
        && $request['text'] === 'Academy notification');
    Http::assertSentCount(2);
});

it('fails safely and records a clear warning when the scheduled bot token is missing', function (): void {
    makeScheduledTelegramMessage(['control_type' => 'control_question']);
    Queue::fake();
    config([
        'services.telegram.bot_token' => 'academy-test-token',
        'services.telegram.scheduled_bot_token' => null,
    ]);
    Http::fake();
    Log::spy();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('queued: 1')
        ->assertExitCode(0);
    $job = Queue::pushed(DeliverScheduledTelegramMessage::class)->sole();
    $job->handle(app(TelegramBotService::class));

    expect(TelegramScheduledMessageDelivery::query()->sole())
        ->status->toBe('failed')
        ->failure_reason->toBe('scheduled_bot_token_missing');
    Log::shouldHaveReceived('warning')->once()->with('Scheduled Telegram bot token is not configured.', [
        'delivery_id' => TelegramScheduledMessageDelivery::query()->sole()->id,
    ]);
    Http::assertNothingSent();
});

it('refuses a sync queue connection so the scheduler command cannot send inline', function (): void {
    makeScheduledTelegramMessage();
    config(['queue.default' => 'sync']);
    Http::fake();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 1; queued: 0; failed: 1; duplicate: 0')
        ->assertExitCode(1);

    expect(TelegramScheduledMessageDelivery::query()->sole()->toArray())
        ->toMatchArray([
            'status' => 'failed',
            'failure_reason' => 'queue_connection_sync',
        ]);
    Http::assertNothingSent();
});

it('catches up a missed minute only inside the configured grace window', function (): void {
    makeScheduledTelegramMessage(['send_time' => '10:59:00']);
    config(['services.telegram.scheduled_delivery_grace_minutes' => 5]);
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('queued: 1')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->sole())
        ->scheduled_for->format('H:i:s')->toBe('10:59:00')
        ->status->toBe('pending');
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
});

it('does not catch up occurrences outside the grace window or from a previous day', function (): void {
    makeScheduledTelegramMessage(['name' => 'Too old', 'send_time' => '10:54:00']);
    makeScheduledTelegramMessage(['name' => 'Yesterday', 'send_time' => '10:59:00', 'weekdays' => [1]]);
    Carbon::setTestNow(Carbon::parse('2026-09-29 11:00:20', 'Europe/Rome'));
    Queue::fake();

    $this->artisan('telegram:scheduled-messages-send')
        ->expectsOutputToContain('Due: 0; queued: 0; failed: 0; duplicate: 0')
        ->assertExitCode(0);

    expect(TelegramScheduledMessageDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('exposes searchable existing chat and topic selectors and persists the selected schedule fields', function (): void {
    $message = makeScheduledTelegramMessage();
    $page = new CreateTelegramScheduledMessage;
    $page->data = ['telegram_chat_record_id' => $message->telegram_chat_record_id];
    $schema = TelegramScheduledMessageResource::form(FilamentSchema::make($page)->model($message)->statePath('data'));
    $components = collect($schema->getComponents())->keyBy(fn ($component) => $component->getName());

    expect($components['telegram_chat_record_id'])->toBeInstanceOf(Select::class)
        ->and($components['telegram_chat_record_id']->isSearchable())->toBeTrue()
        ->and($components['telegram_chat_record_id']->getOptions())->toBe([
            $message->telegram_chat_record_id => 'Test work chat · -100000000001',
        ])
        ->and($components['telegram_topic_record_id'])->toBeInstanceOf(Select::class)
        ->and($components['telegram_topic_record_id']->isSearchable())->toBeTrue()
        ->and($components['telegram_topic_record_id']->getOptions())->toBe([
            $message->telegram_topic_record_id => 'Test topic · thread 42',
        ])
        ->and($components['send_time'])->toBeInstanceOf(TimePicker::class)
        ->and($components['send_time']->getLabel())->toBe('Время отправки (Europe/Rome)');

    $reloaded = TelegramScheduledMessage::query()->findOrFail($message->getKey());

    expect($reloaded->control_type)->toBe('first_cleanings_started')
        ->and($reloaded->send_time)->toStartWith('11:00')
        ->and($reloaded->weekdays)->toBe([1])
        ->and($reloaded->enabled)->toBeTrue()
        ->and($reloaded->telegramChat->title)->toBe('Test work chat')
        ->and($reloaded->telegramTopic->telegram_thread_id)->toBe('42');
});

it('offers enabled known chats and non-apartment topics, scoped strictly to the selected chat', function (): void {
    $firstChat = TelegramChat::query()->create([
        'telegram_chat_id' => '-100000000101', 'title' => 'First forum', 'type' => 'supergroup', 'is_enabled' => true,
    ]);
    $secondChat = TelegramChat::query()->create([
        'telegram_chat_id' => '-100000000202', 'title' => 'Second forum', 'type' => 'supergroup', 'is_enabled' => true,
    ]);
    $disabledChat = TelegramChat::query()->create([
        'telegram_chat_id' => '-100000000303', 'title' => 'Disabled forum', 'type' => 'supergroup', 'is_enabled' => false,
    ]);
    $apartmentless = TelegramTopic::query()->create([
        'telegram_chat_id' => $firstChat->getKey(), 'telegram_thread_id' => '381534', 'title' => 'Duty desk', 'apartment_id' => null, 'is_enabled' => true,
    ]);
    TelegramTopic::query()->create([
        'telegram_chat_id' => $secondChat->getKey(), 'telegram_thread_id' => '71', 'title' => 'Different forum topic', 'is_enabled' => true,
    ]);
    TelegramTopic::query()->create([
        'telegram_chat_id' => $firstChat->getKey(), 'telegram_thread_id' => '72', 'title' => 'Disabled topic', 'is_enabled' => false,
    ]);

    $catalog = app(TelegramDestinationCatalog::class);
    $chats = $catalog->chatOptions();
    $topics = $catalog->topicOptions((int) $firstChat->getKey());
    $otherChatTopic = TelegramTopic::query()->where('telegram_chat_id', $secondChat->getKey())->firstOrFail();

    expect($chats)->toHaveKey($firstChat->getKey())
        ->and($chats)->toHaveKey($secondChat->getKey())
        ->and($chats)->not->toHaveKey($disabledChat->getKey())
        ->and($chats[$firstChat->getKey()])->toContain('First forum', '-100000000101')
        ->and($topics)->toBe([$apartmentless->getKey() => 'Duty desk · thread 381534'])
        ->and($topics)->not->toHaveKey($otherChatTopic->getKey());
});

it('preserves a disabled current destination only while editing its schedule', function (): void {
    $message = makeScheduledTelegramMessage();
    $chat = $message->telegramChat;
    $topic = $message->telegramTopic;
    $chat->update(['is_enabled' => false]);
    $topic->update(['is_enabled' => false]);

    $catalog = app(TelegramDestinationCatalog::class);

    expect($catalog->chatOptions())->not->toHaveKey($chat->getKey())
        ->and($catalog->chatOptions((int) $chat->getKey()))->toHaveKey($chat->getKey())
        ->and($catalog->topicOptions((int) $chat->getKey()))->toBe([])
        ->and($catalog->topicOptions((int) $chat->getKey(), (int) $topic->getKey()))
        ->toBe([$topic->getKey() => 'Test topic · thread 42 · отключена (текущий адресат)']);
});

it('keeps the sender every minute and schedules the scheduled poll every five minutes without scheduling a queue worker', function (): void {
    $events = collect(app(Schedule::class)->events());
    $senderPosition = $events->search(fn ($event): bool => str_contains($event->command ?? '', 'telegram:scheduled-messages-send'));
    $poll = $events->first(fn ($event): bool => str_contains($event->command ?? '', 'telegram:scheduled-poll'));
    $event = $senderPosition === false ? null : $events->get($senderPosition);
    $worker = $events->first(fn ($event): bool => str_contains($event->command ?? '', 'queue:work'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($poll)->not->toBeNull()
        ->and($poll->expression)->toBe('*/5 * * * *')
        ->and($poll->withoutOverlapping)->toBeTrue()
        ->and($worker)->toBeNull();
});

it('validates the existing control form follow-up settings and their defaults', function (): void {
    $message = makeScheduledTelegramMessage();
    $page = new CreateTelegramScheduledMessage;
    $page->data = ['telegram_chat_record_id' => $message->telegram_chat_record_id];
    $schema = TelegramScheduledMessageResource::form(FilamentSchema::make($page)->model($message)->statePath('data'));
    $components = collect($schema->getComponents())->keyBy(fn ($component) => $component->getName());

    expect($components['followup_repeat_enabled']->getDefaultState())->toBeFalse()
        ->and($components['followup_interval_minutes']->getDefaultState())->toBe(60)
        ->and($components['followup_max_repeats']->getDefaultState())->toBe(2)
        ->and($components['followup_reminder_enabled']->getDefaultState())->toBeFalse()
        ->and($components['followup_reminder_minutes']->getDefaultState())->toBe(20);
    foreach ([
        'followup_interval_minutes' => [0, 60],
        'followup_max_repeats' => [3, 2],
        'followup_reminder_minutes' => [0, 20],
    ] as $field => [$invalid, $valid]) {
        $rules = $components[$field]->getValidationRules();
        expect(Validator::make(['value' => $invalid], ['value' => $rules])->fails())->toBeTrue()
            ->and(Validator::make(['value' => $valid], ['value' => $rules])->passes())->toBeTrue();
    }
});

it('queues the new OKS posts independently of the legacy closing controls in the same topic', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true]);
    makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    makeScheduledTelegramMessage(['control_type' => 'first_cleanings_started', 'send_time' => '11:00:00']);
    Queue::fake();

    foreach (['09:30', '10:15', '11:00', '11:05', '12:00', '12:30', '14:00', '16:00', '17:30', '18:00'] as $time) {
        Carbon::setTestNow(Carbon::parse('2026-09-28 '.$time.':20', 'Europe/Rome'));
        $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
        $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    }

    $deliveries = TelegramScheduledMessageDelivery::query()->orderBy('scheduled_for')->get();
    expect($deliveries)->toHaveCount(10)
        ->and($deliveries->pluck('control_type')->all())->toBe([
            'oks_schedule', 'oks_start_ten', 'oks_start_eleven', 'oks_linen', 'oks_first_progress',
            'oks_first_finish', 'oks_guest_arrivals', 'oks_couriers', 'oks_cleanings', 'oks_payments',
        ]);
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 10);
});

it('switches newly scheduled OKS controls to the revised single-question format on 23 November', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true]);
    makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Queue::fake();

    Carbon::setTestNow(Carbon::parse('2026-11-23 11:00:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $first = TelegramScheduledMessageDelivery::query()->where('control_type', 'oks_start_eleven')->sole();
    expect($first->sequence_context[OksControlSchedule::COPY_VERSION] ?? null)->toBe(2)
        ->and(array_keys(OksControlSchedule::questionsFor($first)))->toBe(['start']);

    Carbon::setTestNow(Carbon::parse('2026-11-23 12:30:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $second = TelegramScheduledMessageDelivery::query()->where('control_type', 'oks_first_finish')->sole();
    expect($second->sequence_context[OksControlSchedule::COPY_VERSION] ?? null)->toBe(2)
        ->and($second->sequence_context[OksControlSchedule::SPLIT_FIRST_FINISH] ?? false)->toBeFalse()
        ->and(array_keys(OksControlSchedule::questionsFor($second)))->toBe(['check']);

    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 2);
});

it('queues each V3 OKS card at its exact Rome slot once, independently of previous answers', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true]);
    makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Queue::fake();
    foreach (OksControlSchedule::TIMES as $time => $type) {
        $slot = Carbon::parse('2026-12-07 '.$time, 'Europe/Rome');
        Carbon::setTestNow($slot->copy()->subSecond());
        $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
        expect(TelegramScheduledMessageDelivery::query()->where('control_type', $type)->count())->toBe(0);
        Carbon::setTestNow($slot);
        $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
        $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
        $delivery = TelegramScheduledMessageDelivery::query()->where('control_type', $type)->sole();
        expect($delivery->sequence_context[OksControlSchedule::COPY_VERSION])->toBe(3)
            ->and($delivery->getRawOriginal('scheduled_for'))->toBe($slot->format('Y-m-d H:i:s'));
    }
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, count(OksControlSchedule::TIMES));
});

it('keeps the two OKS questions independent and saves a reason in the original public card', function (): void {
    (require database_path('migrations/2026_10_03_000000_allow_replyless_scheduled_control_responses.php'))->up();
    (require database_path('migrations/2026_10_14_000000_support_scheduled_control_button_responses.php'))->up();
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });
    $duty = new User;
    $duty->forceFill(['name' => 'Дежурный', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '102'])->save();
    $other = $duty->replicate();
    $other->forceFill(['telegram_id' => '103'])->save();
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    $delivery = $anchor->deliveries()->create([
        'control_type' => 'oks_start_eleven', 'bot_type' => 'work', 'status' => 'sent', 'scheduled_for' => now()->startOfMinute(),
        'sent_at' => now(), 'telegram_message_id' => 321, 'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['oks_assignments' => ['navigli' => $duty->id]],
    ]);
    config(['services.telegram.bot_token' => 'test-work', 'services.telegram.bot_username' => 'test_work_bot', 'services.telegram.work_webhook_secret' => 'test-oks-card']);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);

    $initData = function (int $id) use ($delivery): string {
        $values = ['auth_date' => now()->timestamp, 'start_param' => 'oks_'.$delivery->id.'_start_navigli', 'user' => json_encode(['id' => $id])];
        $secret = hash_hmac('sha256', 'test-work', 'WebAppData', true);
        $check = collect($values)->map(fn ($value, $key) => $key.'='.$value)->implode("\n");

        return http_build_query($values + ['hash' => hash_hmac('sha256', $check, $secret)]);
    };
    $this->postJson(route('telegram.auth'), ['init_data' => $initData(999)])->assertForbidden();
    $this->postJson(route('telegram.auth'), ['init_data' => $initData(103)])->assertForbidden();
    expect(User::query()->count())->toBe(2);
    $this->postJson(route('telegram.auth'), ['init_data' => $initData(102)])->assertOk()
        ->assertJsonPath('redirect', route('oks.response.show', [$delivery, 'start', 'navigli']));
    $this->get(route('oks.response.show', [$delivery, 'start', 'navigli']))->assertOk()->assertSee('Какие уборки не начались');
    $this->actingAs($other)->post(route('oks.response.save', [$delivery, 'start', 'navigli']), ['note' => 'Чужой ответ'])->assertForbidden();
    $this->actingAs($duty)->post(route('oks.response.save', [$delivery, 'start', 'navigli']), ['note' => 'Via Vigevano · ждём ключи', 'version' => 0])->assertOk();
    $callback = ['callback_query' => [
        'id' => 'oks-test-positive', 'from' => ['id' => 102, 'is_bot' => false], 'data' => 'oksc:'.$delivery->id.':late:navigli:yes',
        'message' => ['message_id' => 321, 'message_thread_id' => 42, 'chat' => ['id' => -100000000001, 'type' => 'supergroup']],
    ]];
    $this->postJson('/telegram/work-webhook/test-oks-card', $callback)->assertOk();
    $this->postJson('/telegram/work-webhook/test-oks-card', $callback)->assertOk();

    expect($delivery->responses()->count())->toBe(2)
        ->and(app(TelegramScheduledControlResponseService::class)->districtAnswerStates($delivery)['navigli']['telegram:102']['classification'])->toBe('problem');
    $summary = app(TelegramScheduledControlSummaryBuilder::class)->build('2026-09-28');
    $control = collect($summary['controls'])->firstWhere('control_type', 'oks_start_eleven');
    expect($control['status'])->toBe('problem')
        ->and($control['district_results'][0]['conflict'])->toBeFalse()
        ->and($control['district_results'][0]['details'])->toContain('Via Vigevano · ждём ключи');
    $formatter = app(TelegramScheduledControlSummaryRichFormatter::class);
    expect($formatter->richMessage($summary)['markdown'])->toContain('ждём ключи')
        ->and($formatter->fallbackHtml($summary))->toContain('ждём ключи');
    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage'));
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText') && $request['message_id'] === 321
        && str_contains($request['text'], 'ждём ключи') && str_contains($request['text'], 'Освободили') && ! str_contains($request['text'], 'Como'));
});

it('sends one reply reminder for unanswered OKS districts', function (): void {
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00', 'followup_reminder_enabled' => true]);
    $delivery = $anchor->deliveries()->create([
        'control_type' => 'oks_cleanings', 'bot_type' => 'work', 'status' => 'sent', 'scheduled_for' => now()->subMinutes(21),
        'sent_at' => now()->subMinutes(21), 'telegram_message_id' => 321, 'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['oks_assignments' => ['navigli' => 11, 'lodi' => 12]],
    ]);
    config(['services.telegram.bot_token' => 'test-work']);
    $followups = app(TelegramScheduledControlFollowupService::class);
    Queue::fake();
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 322]])]);
    $followups->queueDue();
    $followups->queueDue();
    $followup = $delivery->followups()->sole();
    Queue::assertPushed(DeliverScheduledControlFollowup::class, 1);
    (new DeliverScheduledControlFollowup($followup->id))->handle(app(TelegramBotService::class), $followups);
    expect($followup->refresh()->status)->toBe('sent');
    Http::assertSentCount(1);
    $request = Http::recorded()->sole()[0];
    expect($request['reply_to_message_id'])->toBe(321)
        ->and($request['text'])->toContain('Navigli', 'Lodi')->not->toContain('Como');
});

it('keeps the first cleaning check open when there are no second cleanings and records linen as not applicable', function (): void {
    (require database_path('migrations/2026_10_03_000000_allow_replyless_scheduled_control_responses.php'))->up();
    (require database_path('migrations/2026_10_14_000000_support_scheduled_control_button_responses.php'))->up();
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });
    $duty = User::query()->forceCreate(['name' => 'Дежурный', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '102']);
    config(['services.telegram.bot_token' => 'test-work', 'services.telegram.bot_username' => 'test_work_bot',
        'services.telegram.oks_current_controls_enabled' => true, 'services.telegram.work_webhook_secret' => 'test-oks-skip']);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
    Queue::fake();
    makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    $cards = app(TelegramOksControlCards::class);

    foreach ([
        ['11:05', 'oks_linen', 'check', 'Нет приоритета по белью', 321, 'not_applicable'],
        ['12:30', 'oks_first_finish', 'next', 'Вторых уборок нет', 322, 'unclear'],
    ] as [$time, $type, $key, $label, $messageId, $classification]) {
        Carbon::setTestNow(Carbon::parse('2026-09-28 '.$time.':20', 'Europe/Rome'));
        $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
        $delivery = TelegramScheduledMessageDelivery::query()->where('control_type', $type)->sole();
        $context = [...($delivery->sequence_context ?? []), 'oks_assignments' => ['navigli' => $duty->id], 'oks_rich_card' => true];
        $delivery->update(['status' => 'sent', 'sent_at' => now(), 'telegram_message_id' => $messageId, 'sequence_context' => $context]);

        $form = $this->actingAs($duty)->get(route('oks.card.show', [$delivery->id, 'navigli']));
        $form->assertOk()->assertSee($label)->assertSee('class="choice choice-full"', false);
        $richRows = [];
        preg_match_all('~<tg-button-row>(.*?)</tg-button-row>~s', $cards->payload($delivery)['rich_message']['html'], $richRows);
        $skipRow = collect($richRows[1])->sole(fn ($row): bool => str_contains($row, $label));
        expect(substr_count($skipRow, '<tg-button '))->toBe(1);
        $delivery->sequence_context = [...$context, 'oks_rich_card' => false];
        $legacyRows = collect($cards->payload($delivery)['reply_markup']['inline_keyboard']);
        expect($legacyRows->sole(fn (array $row): bool => str_ends_with($row[0]['text'], $label)))->toHaveCount(1);

        $answer = function (string $question, string $choice) use ($delivery, $messageId): void {
            $this->postJson('/telegram/work-webhook/test-oks-skip', ['callback_query' => [
                'id' => 'oks-'.$messageId.'-'.$question.'-'.$choice, 'from' => ['id' => 102, 'is_bot' => false],
                'data' => 'oksc:'.$delivery->id.':'.$question.':navigli:'.$choice,
                'message' => ['message_id' => $messageId, 'message_thread_id' => 42, 'chat' => ['id' => -100000000001, 'type' => 'supergroup']],
            ]])->assertOk();
        };
        $answer($key, 'skip');
        $delivery->refresh();
        expect($delivery->responses()->sole()->text)->toBe($label)
            ->and($cards->districtEvents($delivery)[0]['classification'])->toBe($classification)
            ->and($cards->waitingDistricts($delivery))->toBe($key === 'next' ? ['Navigli'] : []);
        if ($key === 'next') {
            expect($cards->formQuestions($delivery, 'navigli')['check']['selected'])->toBeNull()
                ->and($cards->formQuestions($delivery, 'navigli')['next']['selected'])->toBe('skip');
            $values = ['auth_date' => now()->timestamp, 'start_param' => 'oks_'.$delivery->id.'_next_navigli', 'user' => json_encode(['id' => 102])];
            $secret = hash_hmac('sha256', 'test-work', 'WebAppData', true);
            $check = collect($values)->map(fn ($value, $field) => $field.'='.$value)->implode("\n");
            $this->postJson(route('telegram.auth'), ['init_data' => http_build_query($values + ['hash' => hash_hmac('sha256', $check, $secret)])])
                ->assertOk()->assertJsonPath('redirect', route('oks.response.show', [$delivery, 'next', 'navigli']));
            $this->get(route('oks.response.show', [$delivery, 'next', 'navigli']))
                ->assertOk()->assertSee('Какие вторые уборки могут начаться позже');
            $answer('check', 'yes');
            expect($cards->waitingDistricts($delivery))->toBe([])
                ->and(collect($cards->districtEvents($delivery))->last()['classification'])->toBe('confirmed');
            $legacyDelivery = clone $delivery;
            $legacyDelivery->sequence_context = ['oks_assignments' => ['navigli' => $duty->id]];
            expect(array_keys($cards->formQuestions($legacyDelivery, 'navigli')))->toBe(['check']);
        }
    }

    $summary = app(TelegramScheduledControlSummaryBuilder::class)->build('2026-09-28');
    $report = app(TelegramScheduledControlSummaryRichFormatter::class)->richMessage($summary)['markdown'];
    expect($report)->toContain('Вторых уборок нет', 'Нет приоритета по белью');
});

it('starts the new OKS shift with individual district answers and only sends controls to active districts', function (): void {
    (require database_path('migrations/2026_10_03_000000_allow_replyless_scheduled_control_responses.php'))->up();
    (require database_path('migrations/2026_10_14_000000_support_scheduled_control_button_responses.php'))->up();
    (require database_path('migrations/2026_11_15_000000_create_shift_duties_table.php'))->up();
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });
    $supervisor = DB::table('users')->insertGetId(['name' => 'Дежурный', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '102']);
    DB::table('users')->insert(['name' => 'Клинер', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '103']);
    $replacement = DB::table('users')->insertGetId(['name' => 'Смена', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '104']);
    config(['services.telegram.oks_current_controls_enabled' => true, 'services.telegram.bot_token' => 'test-work',
        'services.telegram.bot_username' => 'test_work_bot', 'services.telegram.work_webhook_secret' => 'test-oks-opening']);
    makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:00:20', 'Europe/Rome'));
    Queue::fake();
    $openingAttempts = 0;
    Http::fake(function ($request) use (&$openingAttempts) {
        $opening = str_contains((string) ($request['rich_message']['html'] ?? $request['text'] ?? ''), 'Открытие смены');
        if ($opening && str_ends_with($request->url(), '/sendRichMessage') && ++$openingAttempts <= 2) {
            $context = $openingAttempts === 1 ? ['errno' => 7] : [
                'errno' => 28, 'error' => 'Failed to connect: Timeout was reached',
                'connect_time' => 0.0, 'pretransfer_time' => 0.0, 'request_size' => 0,
                'size_upload' => 0.0, 'http_code' => 0,
            ];
            throw new ConnectionException('Connection failed', 0, new ConnectException(
                'Connection failed', new GuzzleRequest('POST', $request->url()), handlerContext: $context,
            ));
        }

        return Http::response(['ok' => true, 'result' => ['message_id' => $opening ? 123 : 124]]);
    });
    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $opening = TelegramScheduledMessageDelivery::sole();
    $job = Queue::pushed(DeliverScheduledTelegramMessage::class)->sole();
    expect(fn () => $job->handle(app(TelegramBotService::class)))->toThrow(ConnectionException::class);
    expect($opening->refresh()->status)->toBe('retrying');
    expect(fn () => $job->handle(app(TelegramBotService::class)))->toThrow(ConnectionException::class);
    expect($opening->refresh()->status)->toBe('retrying');
    $job->handle(app(TelegramBotService::class));
    $job->handle(app(TelegramBotService::class));
    expect($opening->refresh()->status)->toBe('sent')->and($openingAttempts)->toBe(3)
        ->and($opening->failure_reason)->toBeNull();
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendMessage'));

    foreach ([['lodi', 'yes', 103], ['navigli', 'yes', 102], ['como', 'no', 102], ['navigli', 'no', 102]] as $i => [$district, $choice, $actor]) {
        $this->postJson('/telegram/work-webhook/test-oks-opening', ['callback_query' => [
            'id' => 'oks-quick-'.$i, 'from' => ['id' => $actor, 'is_bot' => false], 'data' => 'oks:'.$opening->id.':quick:'.$district.':'.$choice,
            'message' => ['message_id' => 123, 'message_thread_id' => 42, 'chat' => ['id' => -100000000001, 'type' => 'supergroup']],
        ]])->assertOk();
    }
    expect($opening->refresh()->sequence_context['opening_draft'])->toBe(['navigli' => $supervisor, 'como' => 0])
        ->and(ShiftDuty::sole()->user_id)->toBe($supervisor);

    Carbon::setTestNow(Carbon::parse('2026-09-28 09:30:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertExitCode(0);
    $control = TelegramScheduledMessageDelivery::query()->where('control_type', 'oks_schedule')->sole();
    (new DeliverScheduledTelegramMessage($control->id, now()->toImmutable()->addHour()))->handle(app(TelegramBotService::class));
    expect($control->refresh()->sequence_context['oks_assignments'])->toBe(['navigli' => $supervisor])
        ->and($control->failure_reason)->toBeNull();
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendRichMessage')
        && str_contains((string) ($request['rich_message']['html'] ?? ''), 'Время уборок и заметки')
        && str_contains($request['rich_message']['html'], 'Navigli') && ! str_contains($request['rich_message']['html'], 'Como')
        && str_contains($request['rich_message']['html'], 'oksc:'.$control->id.':check:navigli:yes'));

    $clickHandoff = function (string $action, int $actor, int $sequence) use ($opening): void {
        $this->postJson('/telegram/work-webhook/test-oks-opening', ['callback_query' => [
            'id' => 'oks-handoff-'.$sequence, 'from' => ['id' => $actor, 'is_bot' => false],
            'data' => 'oks:'.$opening->id.':quick:navigli:'.$action,
            'message' => ['message_id' => 123, 'message_thread_id' => 42, 'chat' => ['id' => -100000000001, 'type' => 'supergroup']],
        ]])->assertOk();
    };
    $clickHandoff('release:0', 104, 1);
    expect($opening->refresh()->sequence_context['opening_handoffs'] ?? [])->toBe([]);
    $clickHandoff('release:0', 102, 2);
    expect($opening->refresh()->sequence_context['opening_handoffs']['navigli']['pending'])->toBeTrue()
        ->and(ShiftDuty::sole()->user_id)->toBe($supervisor);
    $clickHandoff('accept:1', 103, 3);
    $clickHandoff('accept:1', 102, 4);
    expect(ShiftDuty::sole()->user_id)->toBe($supervisor);
    $clickHandoff('accept:1', 104, 5);
    $clickHandoff('accept:1', 102, 6);
    $clickHandoff('release:0', 104, 7);
    expect($opening->refresh()->sequence_context['opening_draft'])->toBe(['navigli' => $replacement, 'como' => 0])
        ->and($opening->sequence_context['opening_handoffs']['navigli']['pending'])->toBeFalse()
        ->and($opening->sequence_context['opening_handoffs']['navigli']['history'])->toHaveCount(2)
        ->and(ShiftDuty::sole()->user_id)->toBe($replacement)
        ->and($control->refresh()->sequence_context['oks_assignments'])->toBe(['navigli' => $replacement]);
    $cards = app(TelegramOksControlCards::class);
    expect($cards->canAnswer($control, 'check', 'navigli', User::findOrFail($replacement)))->toBeTrue()
        ->and($cards->canAnswer($control, 'check', 'navigli', User::findOrFail($supervisor)))->toBeFalse();
    $service = app(\App\Services\Telegram\TelegramShiftOpening::class);
    $service->reassignToday($opening, ['navigli'], User::findOrFail($supervisor));
    expect(ShiftDuty::sole()->user_id)->toBe($supervisor)
        ->and($control->refresh()->sequence_context['oks_assignments'])->toBe(['navigli' => $supervisor])
        ->and($opening->refresh()->sequence_context['opening_handoffs']['navigli']['history'])->toHaveCount(3);
});

it('corrects an OKS opening with permissions, versions, history and existing-card reconciliation', function (): void {
    (require database_path('migrations/2026_10_03_000000_allow_replyless_scheduled_control_responses.php'))->up();
    (require database_path('migrations/2026_10_14_000000_support_scheduled_control_button_responses.php'))->up();
    (require database_path('migrations/2026_11_15_000000_create_shift_duties_table.php'))->up();
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });

    foreach ([['First', 'supervisor', '102'], ['Second', 'supervisor', '103'], ['Admin', 'admin', '104']] as [$name, $role, $telegramId]) {
        DB::table('users')->insert(['name' => $name, 'role' => $role, 'status' => 'approved', 'is_active' => true, 'telegram_id' => $telegramId]);
    }
    $owner = User::query()->where('telegram_id', '102')->firstOrFail();
    $other = User::query()->where('telegram_id', '103')->firstOrFail();
    $admin = User::query()->where('telegram_id', '104')->firstOrFail();
    config(['services.telegram.bot_token' => 'test-work', 'services.telegram.bot_username' => 'test_work_bot']);
    Queue::fake();
    Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 777]]));

    $anchor = makeScheduledTelegramMessage();
    $opening = $anchor->deliveries()->create([
        'control_type' => ScheduledControlTypes::SHIFT_OPENING, 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => '2026-09-28 09:00:00', 'sent_at' => '2026-09-28 09:00:02', 'telegram_message_id' => 777,
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['opening_quick' => true, 'oks_rich_card' => true, 'opening_draft' => ['certosa' => 0]],
    ]);
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:30:20', 'Europe/Rome'));
    $this->actingAs($owner)->get(route('oks.opening.today'))->assertForbidden();
    $this->actingAs($admin)->get(route('oks.opening.today'))->assertRedirect(route('oks.card.show', $opening));
    $service = app(\App\Services\Telegram\TelegramShiftOpening::class);
    $bot = app(TelegramBotService::class);
    expect($service->canCorrect($opening, 'certosa', $owner))->toBeFalse()
        ->and($service->canCorrect($opening, 'certosa', $admin))->toBeTrue();
    $service->mark($opening, 'como', $owner, 'no', $bot);
    $service->mark($opening, 'navigli', $other, 'yes', $bot);
    $opening->refresh();
    expect($opening->sequence_context['opening_authors']['como'])->toBe($owner->id)
        ->and($service->answerVersion($opening, 'como'))->toBe(1)
        ->and($service->payload($opening)['rich_message']['html'])->toContain('Изменить ответ');

    $card = $anchor->deliveries()->create([
        'control_type' => 'oks_schedule', 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => '2026-09-28 09:30:00', 'sent_at' => '2026-09-28 09:30:02', 'telegram_message_id' => 778,
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['oks_assignments' => ['navigli' => $other->id], 'oks_rich_card' => true],
    ]);
    $cards = app(TelegramOksControlCards::class);
    $cards->save($card, 'check', 'navigli', $other, 'yes', 'Проверили');
    $replyId = $card->responses()->sole()->id;
    $route = route('oks.card.save', [$opening, 'como']);
    $answer = ['answers' => ['opening' => ['choice' => 'yes', 'version' => 1]]];

    $this->actingAs($other)->get(route('oks.card.show', [$opening, 'como']))->assertForbidden();
    $this->post($route, $answer)->assertForbidden();
    $this->actingAs($owner)->get(route('oks.card.show', [$opening, 'como']))->assertOk()
        ->assertSee('Подтвердить изменение');
    $this->post($route, $answer)->assertOk()->assertSee('Ответ исправлен.');
    expect($opening->refresh()->sequence_context['opening_draft'])->toBe(['certosa' => 0, 'como' => $owner->id, 'navigli' => $other->id])
        ->and($service->answerVersion($opening, 'como'))->toBe(2)
        ->and($opening->sequence_context['opening_history'][0]['old'])->toBe(0)
        ->and($opening->sequence_context['opening_history'][0]['new'])->toBe($owner->id)
        ->and($opening->sequence_context['opening_history'][0]['actor_id'])->toBe($owner->id)
        ->and(ShiftDuty::query()->where('district_key', 'como')->sole()->user_id)->toBe($owner->id)
        ->and($service->assignmentsFor($card))->toBe(['como' => $owner->id, 'navigli' => $other->id]);

    // Replayed or outdated forms must not change the current answer.
    $this->post($route, ['answers' => ['opening' => ['choice' => 'no', 'version' => 1]]])->assertConflict();
    expect($service->answerVersion($opening->refresh(), 'como'))->toBe(2);
    Queue::assertPushed(RefreshTelegramOksOpening::class);
    $service->reconcileCorrectedCards($opening);
    $service->reconcileCorrectedCards($opening);
    expect($card->refresh()->sequence_context['oks_assignments'])->toBe(['navigli' => $other->id, 'como' => $owner->id])
        ->and($card->responses()->sole()->id)->toBe($replyId);
    Queue::assertPushed(RefreshTelegramOksCard::class);

    // Admin may correct another user's answer; previously sent cards are not erased.
    $this->actingAs($admin)->post($route, ['answers' => ['opening' => ['choice' => 'no', 'version' => 2]]])
        ->assertOk()->assertSee('Ответ исправлен.');
    $service->reconcileCorrectedCards($opening);
    expect($opening->refresh()->sequence_context['opening_draft']['como'])->toBe(0)
        ->and($service->answerVersion($opening, 'como'))->toBe(3)
        ->and($opening->sequence_context['opening_history'][1]['actor_id'])->toBe($admin->id)
        ->and(ShiftDuty::query()->where('district_key', 'como')->exists())->toBeFalse()
        ->and($service->assignmentsFor($card))->toBe(['navigli' => $other->id])
        ->and($card->refresh()->sequence_context['oks_assignments']['como'])->toBe($owner->id)
        ->and($card->responses()->sole()->id)->toBe($replyId);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendMessage') || str_ends_with($request->url(), '/sendRichMessage'));
    Carbon::setTestNow();
});

it('runs interactive OKS cards in the requested topic without altering the work shift or summary', function (): void {
    (require database_path('migrations/2026_10_03_000000_allow_replyless_scheduled_control_responses.php'))->up();
    (require database_path('migrations/2026_10_14_000000_support_scheduled_control_button_responses.php'))->up();
    (require database_path('migrations/2026_11_15_000000_create_shift_duties_table.php'))->up();
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });
    DB::table('users')->insert([
        ['name' => 'Дежурный', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '102'],
        ['name' => 'Второй дежурный', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '103'],
    ]);
    config(['services.telegram.bot_token' => 'test-work', 'services.telegram.bot_username' => 'test_work_bot',
        'services.telegram.work_webhook_secret' => 'test-oks-live', 'services.telegram.oks_current_controls_enabled' => false]);
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    $sent = 123;
    $finishAttempts = 0;
    $failNoteEdit = true;
    Http::fake(function ($request) use (&$sent, &$finishAttempts, &$failNoteEdit) {
        $html = $request['rich_message']['html'] ?? '';
        if (str_contains($html, 'ПРОВЕРКА ДОСТАВОК ПОСТЕЛЬНОГО БЕЛЬЯ')) {
            return Http::response(['ok' => false, 'description' => 'Bad Request: rich messages are disabled'], 400);
        }
        if (str_ends_with($request->url(), '/sendRichMessage')) {
            $title = explode('</h2>', $html, 2)[0];
            if (str_contains($title, 'ПОВТОРНЫЙ КОНТРОЛЬ ЗАВЕРШЕНИЯ ПЕРВЫХ УБОРОК') && ++$finishAttempts === 1) {
                return Http::response(['ok' => false], 503);
            }
        }
        if ($failNoteEdit && str_ends_with($request->url(), '/editMessageText')
            && str_contains($html, 'Нужна помощь &lt;PM&gt;')) {
            $failNoteEdit = false;

            return Http::response(['ok' => false], 503);
        }

        return Http::response(['ok' => true, 'result' => ['message_id' => $sent++]]);
    });
    $args = ['--template' => $anchor->id, '--chat' => '-100000000001', '--thread' => '134'];
    $this->artisan('telegram:oks-test', ['stage' => 'cards'] + $args)->assertExitCode(1);
    $this->artisan('telegram:oks-test', ['stage' => 'opening'] + $args)->assertSuccessful();
    $opening = TelegramScheduledMessageDelivery::query()->withOksTests()->sole();
    expect($opening->message_thread_id)->toBe('134');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendRichMessage')
        && str_contains((string) ($request['rich_message']['html'] ?? ''), '<details><summary>Отметить районы / дежурство</summary>')
        && ! isset($request['reply_markup']));

    $initData = function (TelegramScheduledMessageDelivery $delivery, int $id, ?string $startParam = null): string {
        $fields = ['auth_date' => now()->timestamp, 'start_param' => $startParam ?? 'oks_card_'.$delivery->id, 'user' => json_encode(['id' => $id])];
        $key = hash_hmac('sha256', 'test-work', 'WebAppData', true);
        $data = collect($fields)->map(fn ($value, $name): string => $name.'='.$value)->implode("\n");

        return http_build_query($fields + ['hash' => hash_hmac('sha256', $data, $key)]);
    };
    $first = User::query()->where('telegram_id', 102)->firstOrFail();
    ShiftDuty::query()->create(['date' => '2026-09-28', 'district_key' => 'lodi', 'user_id' => $first->id]);
    $this->postJson(route('telegram.auth'), ['init_data' => $initData($opening, 102)])->assertOk()
        ->assertJsonPath('redirect', route('oks.card.show', $opening));
    $this->get(route('oks.card.show', $opening))->assertOk()->assertSee('Certosa');
    foreach (['lodi' => 'no', 'certosa' => 'yes', 'navigli' => 'yes'] as $district => $choice) {
        $this->post(route('oks.card.save', [$opening, $district]), ['answers' => ['opening' => ['choice' => $choice]]])->assertOk();
    }
    $this->postJson(route('telegram.auth'), ['init_data' => $initData($opening, 103)])->assertOk();
    $this->post(route('oks.card.save', [$opening, 'como']), ['answers' => ['opening' => ['choice' => 'yes']]])->assertOk();
    expect(ShiftDuty::query()->sole()->district_key)->toBe('lodi');
    $this->artisan('telegram:oks-test', ['stage' => 'cards'] + $args)->assertExitCode(1);
    $this->artisan('telegram:oks-test', ['stage' => 'cards'] + $args)->assertExitCode(1);
    expect(TelegramScheduledMessageDelivery::query()->withOksTests()->count())->toBe(11)
        ->and(TelegramScheduledMessageDelivery::query()->withOksTests()->whereNull('telegram_message_id')->sole()->control_type)->toBe('oks_first_finish')
        ->and(TelegramScheduledMessageDelivery::query()->count())->toBe(0);
    $posts = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/sendRichMessage'));
    expect($posts)->toHaveCount(11);
    foreach ($posts as [$request]) {
        expect($request['message_thread_id'])->toBe(134)
            ->and(substr_count($request['rich_message']['html'], '<details>'))->toBe(1)
            ->and(explode('</h2>', $request['rich_message']['html'], 2)[0])->not->toMatch('/^<h2>ТЕСТ ОКС · \\d{2}:\\d{2} · /u')
            ->and(isset($request['reply_markup']))->toBeFalse();
    }
    $fallback = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/sendMessage'))->sole()[0];
    expect($fallback['message_thread_id'])->toBe(134)
        ->and($fallback['text'])->toContain('ПРОВЕРКА ДОСТАВОК ПОСТЕЛЬНОГО БЕЛЬЯ', 'Постельное бельё доставлено в приоритетные квартиры?')
        ->and($fallback['reply_markup']['inline_keyboard'][0][0]['text'])->toBe('Открыть контроль');

    $card = TelegramScheduledMessageDelivery::query()->withOksTests()->where('control_type', 'oks_start_eleven')->sole();
    $cardPost = $posts->first(fn ($pair) => $pair[1]->json('result.message_id') === $card->telegram_message_id)[0]['rich_message']['html'];
    expect(explode('<details>', $cardPost, 2)[0])->toContain('ГОСТИ С ПОЗДНИМ ВЫЕЗДОМ ОСВОБОДИЛИ КВАРТИРЫ?', 'EXTRA TIME')
        ->and($cardPost)->toContain('<h2>ТЕСТ ОКС · ⏰ ВСЕ УБОРКИ, ЗАПЛАНИРОВАННЫЕ ДО 11:00, НАЧАЛИСЬ?</h2>');
    $this->get(route('oks.card.show', $card))->assertRedirect(route('oks.card.show', [$card, 'como']));
    $this->get(route('oks.card.show', [$card, 'certosa']))->assertForbidden();
    $this->postJson(route('telegram.auth'), ['init_data' => $initData($card, 102)])->assertOk()
        ->assertJsonPath('redirect', route('oks.card.show', $card));
    $this->get(route('oks.card.show', $card))->assertOk()->assertSee('Certosa')->assertSee('Navigli')->assertDontSee('Como');
    $this->get(route('oks.card.show', [$card, 'certosa']))->assertOk()->assertSee('EXTRA TIME');
    $answers = ['start' => ['choice' => 'yes', 'version' => 0], 'late' => ['choice' => 'note', 'version' => 0]];
    $saveRoute = route('oks.card.save', [$card, 'certosa']);
    $this->postJson($saveRoute, ['answers' => $answers])->assertUnprocessable()->assertJsonValidationErrors('answers.late.note');
    expect($card->responses()->count())->toBe(0);
    $answers['late']['note'] = 'Тестовая причина';
    $this->post($saveRoute, ['answers' => $answers])->assertOk()->assertSee('Ответ сохранён.');
    $this->post($saveRoute, ['answers' => $answers])->assertOk();
    expect($card->responses()->pluck('classification', 'classification_reason')->all())->toBe(['oks_card:start' => 'confirmed', 'oks_card:late' => 'problem'])
        ->and($card->responses()->where('classification', 'problem')->sole()->text)->toBe('Тестовая причина');
    $answers['start'] = ['choice' => 'note', 'version' => $card->responses()->where('classification', 'confirmed')->sole()->id, 'note' => 'Корректировка'];
    $answers['late']['note'] = 'Ответ из устаревшей формы';
    $this->post($saveRoute, ['answers' => $answers])->assertConflict();
    expect($card->responses()->count())->toBe(2);
    expect(app(TelegramScheduledControlSummaryBuilder::class)->build('2026-09-28')['deliveries'] ?? [])->toBe([]);
    $edits = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/editMessageText') && $request['message_id'] === $card->telegram_message_id);
    expect($edits)->toHaveCount(1)
        ->and($edits->sole()[0]['rich_message']['html'])->toContain('ТЕСТ ОКС', 'Гости ещё в квартире', 'Тестовая причина');

    $message = ['message_id' => $card->telegram_message_id, 'message_thread_id' => 134, 'chat' => ['id' => -100000000001, 'type' => 'supergroup']];
    $this->postJson('/telegram/work-webhook/test-oks-live', ['callback_query' => [
        'id' => 'native-start', 'from' => ['id' => 102, 'is_bot' => false],
        'data' => 'oksc:'.$card->id.':start:navigli:yes', 'message' => $message,
    ]])->assertOk();
    $noteParam = 'oks_'.$card->id.'_late_navigli';
    $cardHtml = $posts->first(fn ($pair) => $pair[1]->json('result.message_id') === $card->telegram_message_id)[0]['rich_message']['html'];
    expect($cardHtml)->toContain('<tg-button type="url" url="https://t.me/test_work_bot?startapp='.$noteParam.'&amp;mode=compact"')
        ->not->toContain(':late:navigli:note');
    $this->postJson(route('telegram.auth'), ['init_data' => $initData($card, 103, $noteParam)])->assertForbidden();
    $this->postJson(route('telegram.auth'), ['init_data' => $initData($card, 102, $noteParam)])->assertOk()
        ->assertJsonPath('redirect', route('oks.response.show', [$card, 'late', 'navigli']));
    $this->get(route('oks.response.show', [$card, 'late', 'navigli']))->assertOk();
    $note = 'Нужна помощь <PM>. '.str_repeat('Ждём ответа. ', 18).'Гость пока в квартире.';
    Queue::fake();
    $hashBeforeNote = $card->refresh()->render_hash;
    $this->post(route('oks.response.save', [$card, 'late', 'navigli']), ['note' => $note, 'version' => 0])->assertOk()
        ->assertSee('Ответ сохранён. Карточка пока не обновилась.');
    expect($card->responses()->where('district_key', 'navigli')->count())->toBe(2)
        ->and($card->refresh()->render_hash)->toBe($hashBeforeNote);
    $refresh = Queue::pushed(RefreshTelegramOksCard::class)->sole();
    $refresh->handle(app(TelegramOksControlCards::class));
    expect($card->refresh()->render_hash)->not->toBe($hashBeforeNote);
    Http::assertSent(fn ($request, $response) => str_ends_with($request->url(), '/editMessageText') && $response?->successful() && $request['message_id'] === $card->telegram_message_id
        && str_contains(explode('<details>', $request['rich_message']['html'], 2)[0], e($note)));

    $linen = TelegramScheduledMessageDelivery::query()->withOksTests()->where('control_type', 'oks_linen')->sole();
    $this->postJson(route('telegram.auth'), ['init_data' => $initData($linen, 102)])->assertOk()
        ->assertJsonPath('redirect', route('oks.card.show', $linen));
    $linenNote = 'Постельное бельё пока в пути & ждём курьера.';
    $this->post(route('oks.card.save', [$linen, 'navigli']), ['answers' => ['check' => [
        'choice' => 'note', 'version' => 0, 'note' => $linenNote,
    ]]])->assertOk()->assertSee('Ответ сохранён.');
    Http::assertSent(fn ($request, $response) => str_ends_with($request->url(), '/editMessageText') && $response?->successful()
        && $request['message_id'] === $linen->telegram_message_id && str_contains($request['text'] ?? '', e($linenNote)));
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendMessage')))->toHaveCount(1);

    // Simulate a published card carrying the previous renderer's hash.
    $card->update(['render_hash' => str_repeat('0', 64)]);
    $this->artisan('telegram:oks-test', ['stage' => 'cards', '--retry-unconfirmed' => '12:30'] + $args)->assertSuccessful();
    expect($finishAttempts)->toBe(2)
        ->and(TelegramScheduledMessageDelivery::query()->withOksTests()->whereNull('telegram_message_id')->count())->toBe(0)
        ->and($card->refresh()->render_hash)->not->toBe(str_repeat('0', 64))
        ->and(Http::recorded(fn ($request) => str_ends_with($request->url(), '/sendRichMessage')))->toHaveCount(12);
});

it('retries only a proven pre-connect OKS timeout, never an ambiguous POST timeout', function (array $transport, bool $safe): void {
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    $delivery = $anchor->deliveries()->create([
        'control_type' => 'oks_linen', 'bot_type' => 'work', 'status' => 'retrying', 'scheduled_for' => now(),
        'chat_id' => '-100000000001', 'message_thread_id' => '42', 'sequence_context' => ['oks_assignments' => ['navigli' => 11]],
    ]);
    config(['services.telegram.bot_token' => 'test-work', 'services.telegram.bot_username' => 'test_work_bot']);
    $attempts = 0;
    Http::fake(function ($request) use (&$attempts, $transport) {
        if (++$attempts === 1) {
            throw new ConnectionException('Timed out', 0, new ConnectException(
                'Timed out', new GuzzleRequest('POST', $request->url()), handlerContext: $transport,
            ));
        }

        return Http::response(['ok' => true, 'result' => ['message_id' => 900]]);
    });
    $job = new DeliverScheduledTelegramMessage($delivery->id, now()->toImmutable()->addHour());
    if ($safe) {
        expect(fn () => $job->handle(app(TelegramBotService::class)))->toThrow(ConnectionException::class);
        expect($delivery->fresh()->status)->toBe('retrying');
    } else {
        $job->handle(app(TelegramBotService::class));
        expect($delivery->fresh()->status)->toBe('uncertain');
    }
    $job->handle(app(TelegramBotService::class));
    expect($attempts)->toBe($safe ? 2 : 1)
        ->and($delivery->fresh()->status)->toBe($safe ? 'sent' : 'uncertain');
    if ($safe) {
        expect($delivery->fresh()->failure_reason)->toBeNull();
    }
})->with([
    'connect timeout' => [[
        'errno' => 28, 'error' => 'Connection timed out after 3000 milliseconds',
        'connect_time' => 0.0, 'pretransfer_time' => 0.0, 'request_size' => 0, 'size_upload' => 0.0, 'http_code' => 0,
    ], true],
    'response timeout after upload' => [[
        'errno' => 28, 'error' => 'Operation timed out',
        'connect_time' => 0.1, 'pretransfer_time' => 0.2, 'request_size' => 200, 'size_upload' => 100.0, 'http_code' => 0,
    ], false],
    'missing transfer statistics' => [['errno' => 28, 'error' => 'Connection timed out'], false],
]);

it('does not send an OKS card again when Telegram delivery is uncertain', function (): void {
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    $delivery = $anchor->deliveries()->create([
        'control_type' => 'oks_linen', 'bot_type' => 'work', 'status' => 'retrying', 'scheduled_for' => now(),
        'chat_id' => '-100000000001', 'message_thread_id' => '42', 'sequence_context' => ['oks_assignments' => ['navigli' => 11]],
    ]);
    config(['services.telegram.bot_token' => 'test-work', 'services.telegram.bot_username' => 'test_work_bot']);
    $attempts = 0;
    Http::fake(function () use (&$attempts): never {
        $attempts++;
        throw new ConnectionException('No confirmation from Telegram');
    });
    $job = new DeliverScheduledTelegramMessage($delivery->id, now()->toImmutable()->addHour());
    $job->handle(app(TelegramBotService::class));
    $job->handle(app(TelegramBotService::class));
    expect($delivery->fresh()->status)->toBe('uncertain')->and($attempts)->toBe(1);
});


it('saves OKS callbacks before acknowledging and refreshes Telegram cards in background', function (): void {
    (require database_path('migrations/2026_10_03_000000_allow_replyless_scheduled_control_responses.php'))->up();
    (require database_path('migrations/2026_10_14_000000_support_scheduled_control_button_responses.php'))->up();
    (require database_path('migrations/2026_11_15_000000_create_shift_duties_table.php'))->up();

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });

    $duty = User::query()->forceCreate([
        'name' => 'Дежурный', 'role' => 'supervisor',
        'status' => 'approved', 'is_active' => true, 'telegram_id' => '102',
    ]);
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    config([
        'services.telegram.work_fast_callbacks_enabled' => true,
        'services.telegram.bot_token' => 'test-work-token',
        'services.telegram.bot_username' => 'test_work_bot',
        'services.telegram.work_webhook_secret' => 'test-fast-callbacks',
    ]);
    Queue::fake();
    Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);

    $message = function (int $messageId): array {
        return ['message_id' => $messageId, 'message_thread_id' => 42,
            'chat' => ['id' => -100000000001, 'type' => 'supergroup']];
    };
    $click = function (string $id, string $data, int $messageId) use ($message): void {
        $this->postJson('/telegram/work-webhook/test-fast-callbacks', [
            'callback_query' => [
                'id' => $id,
                'from' => ['id' => 102, 'is_bot' => false, 'first_name' => 'Дежурный'],
                'data' => $data, 'message' => $message($messageId),
            ],
        ])->assertOk();
    };

    $oks = $anchor->deliveries()->create([
        'control_type' => 'oks_schedule', 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => now()->startOfMinute(), 'sent_at' => now(), 'telegram_message_id' => 501,
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['oks_assignments' => ['navigli' => $duty->id]],
    ]);

    $click('fast-oks-1', 'oksc:'.$oks->id.':check:navigli:yes', 501);
    expect($oks->responses()->count())->toBe(1);
    Queue::assertPushed(RefreshTelegramOksCard::class, 1);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
        && $request['callback_query_id'] === 'fast-oks-1'
        && $request['text'] === 'Ответ сохранён. Сводка обновится автоматически; повторно отвечать не нужно.'
        && ! ($request['show_alert'] ?? false));
    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText'));

    // Unauthorized OKS actions open the native error dialog, without saving an answer.
    $click('fast-oks-denied', 'oksc:'.$oks->id.':check:lambrate:yes', 501);
    expect($oks->responses()->count())->toBe(1);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
        && $request['callback_query_id'] === 'fast-oks-denied'
        && $request['show_alert'] === true
        && $request['text'] === 'Ответить может дежурный этого района.');

    // Re-delivering the same callback does not duplicate the stored answer.
    $click('fast-oks-1', 'oksc:'.$oks->id.':check:navigli:yes', 501);
    expect($oks->responses()->count())->toBe(1);

    $opening = $anchor->deliveries()->create([
        'control_type' => ScheduledControlTypes::SHIFT_OPENING,
        'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => now()->startOfDay()->setTime(9, 0), 'sent_at' => now(),
        'telegram_message_id' => 502, 'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['opening_quick' => true],
    ]);
    $click('fast-opening-1', 'oks:'.$opening->id.':quick:navigli:yes', 502);
    expect($opening->refresh()->sequence_context['opening_draft']['navigli'])->toBe($duty->id);
    Queue::assertPushed(RefreshTelegramOksOpening::class, 1);
    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText'));

    $control = $anchor->deliveries()->create([
        'control_type' => 'first_cleanings_started', 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => now()->startOfMinute()->addMinute(), 'sent_at' => now(),
        'telegram_message_id' => 503, 'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['oks_assignments' => ['navigli' => $duty->id]],
    ]);
    $click('fast-work-1', 'sc:'.$control->id.':navigli:yes', 503);
    expect($control->responses()->count())->toBe(1);
    Queue::assertPushed(RefreshTelegramWorkControlMessage::class, 1);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
        && $request['callback_query_id'] === 'fast-work-1'
        && $request['text'] === 'Ответ сохранён.');
    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText'));

    // The existing retryable jobs edit cards only after the user has been acknowledged.
    Queue::pushed(RefreshTelegramOksCard::class)->first()->handle(app(TelegramOksControlCards::class));
    Queue::pushed(RefreshTelegramOksOpening::class)->sole()->handle(
        app(\App\Services\Telegram\TelegramShiftOpening::class),
        app(TelegramBotService::class),
    );
    Queue::pushed(RefreshTelegramWorkControlMessage::class)->sole()->handle(
        app(\App\Services\Telegram\TelegramWorkControlMessageSync::class),
    );
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/editMessageText')
        && in_array((int) $request['message_id'], [501, 502, 503], true));

    // A rejected Telegram acknowledgement must not undo a saved partial answer.
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['ok' => false, 'description' => 'Bad Request: query is too old and response timeout expired'], 400)]);
    $partial = $anchor->deliveries()->create([
        'control_type' => 'oks_start_ten', 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => now()->startOfMinute()->addMinutes(2), 'sent_at' => now(),
        'telegram_message_id' => 504, 'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['oks_assignments' => ['navigli' => $duty->id], 'oks_rich_card' => true],
    ]);
    $cards = app(TelegramOksControlCards::class);
    $partial->update(['render_hash' => $cards->payload($partial)['render_hash']]);
    $click('partial-oks-1', 'oksc:'.$partial->id.':start:navigli:yes', 504);
    expect($partial->responses()->count())->toBe(1);
    $partial->refresh();
    $payload = $cards->payload($partial);
    expect($payload['text'])->toContain('✅ Уборки начались', 'Поздние выезды — ждём ответа')
        ->and($partial->render_hash)->not->toBe($payload['render_hash']);
    $click('partial-oks-2', 'oksc:'.$partial->id.':start:navigli:yes', 504);
    expect($partial->responses()->count())->toBe(1);

    // The periodic reconciliation requeues a stale card even after the original jobs are lost.
    Queue::fake();
    expect($cards->reconcileCurrentDay())->toBe(1)
        ->and($cards->reconcileCurrentDay())->toBe(0);
    Queue::assertPushed(RefreshTelegramOksCard::class, fn ($job): bool => $job->deliveryId === $partial->id);
});


it('recovers the OKS opening after explicit absence confirmation and resumes skipped production cards', function (): void {
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    config([
        'services.telegram.oks_current_controls_enabled' => true,
        'services.telegram.bot_token' => 'test-work',
        'services.telegram.bot_username' => 'test_work_bot',
        'cache.default' => 'array',
    ]);
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-11-23 09:05:20', 'Europe/Rome'));

    $opening = $anchor->deliveries()->create([
        'control_type' => ScheduledControlTypes::SHIFT_OPENING,
        'bot_type' => 'work', 'status' => 'pending',
        'scheduled_for' => now()->setTime(9, 0),
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['opening_quick' => true],
    ]);
    $attempts = 0;
    Http::fake(function () use (&$attempts): never {
        $attempts++;
        throw new ConnectionException('No confirmation from Telegram');
    });
    $original = new DeliverScheduledTelegramMessage($opening->id, now()->toImmutable()->addHour());
    $original->handle(app(TelegramBotService::class));
    $original->handle(app(TelegramBotService::class));
    expect($opening->refresh()->status)->toBe('uncertain')->and($attempts)->toBe(1);

    Carbon::setTestNow(Carbon::parse('2026-11-23 09:35:20', 'Europe/Rome'));
    $card = $anchor->deliveries()->create([
        'control_type' => 'oks_schedule', 'bot_type' => 'work', 'status' => 'pending',
        'scheduled_for' => now()->setTime(9, 30),
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => [OksControlSchedule::COPY_VERSION => 2],
    ]);
    (new DeliverScheduledTelegramMessage($card->id, now()->toImmutable()->addHour()))->handle(app(TelegramBotService::class));
    expect($card->refresh()->status)->toBe('skipped')
        ->and($card->failure_reason)->toBe('oks_opening_unavailable');

    Carbon::setTestNow(Carbon::parse('2026-11-23 10:40:20', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $this->artisan('telegram:oks-recover', ['delivery' => $opening->id])->assertExitCode(2);
    Queue::assertNotPushed(RecoverOksDelivery::class);
    $this->artisan('telegram:oks-recover', ['delivery' => $opening->id, '--confirmed-absent' => true])->assertSuccessful();
    $recover = Queue::pushed(RecoverOksDelivery::class)->sole();

    // Reset the HTTP factory so the successful response does not share the timeout stub.
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 900]])]);
    $recover->handle(app(TelegramBotService::class));
    $recover->handle(app(TelegramBotService::class));
    expect($opening->refresh()->status)->toBe('sent')->and($opening->telegram_message_id)->toBe(900);
    Http::assertSentCount(1);

    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    Queue::assertPushed(RecoverOksDelivery::class, 1);

    $opening->update(['sequence_context' => [...$opening->sequence_context, 'opening_draft' => ['navigli' => 11]]]);
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    Queue::assertPushed(RecoverOksDelivery::class, 2);
    $recoverCard = Queue::pushed(RecoverOksDelivery::class, fn ($job) => $job->deliveryId === $card->id)->sole();
    $recoverCard->handle(app(TelegramBotService::class));
    $recoverCard->handle(app(TelegramBotService::class));
    expect($card->refresh()->status)->toBe('sent')
        ->and($card->sequence_context['oks_assignments'])->toBe(['navigli' => 11])
        ->and($card->sequence_context[OksControlSchedule::COPY_VERSION])->toBe(2);
    expect(TelegramScheduledMessageDelivery::query()->count())->toBe(2);
    Http::assertSentCount(2);
});

it('does not reopen an uncertain OKS delivery twice when the manual recovery also times out', function (): void {
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    config([
        'services.telegram.oks_current_controls_enabled' => true,
        'services.telegram.bot_token' => 'test-work',
        'services.telegram.bot_username' => 'test_work_bot',
    ]);
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Carbon::setTestNow(Carbon::parse('2026-11-23 09:05:20', 'Europe/Rome'));
    $opening = $anchor->deliveries()->create([
        'control_type' => ScheduledControlTypes::SHIFT_OPENING, 'bot_type' => 'work',
        'status' => 'uncertain', 'failure_reason' => 'opening_delivery_unconfirmed',
        'scheduled_for' => now()->setTime(9, 0),
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['opening_quick' => true],
    ]);
    Carbon::setTestNow(Carbon::parse('2026-11-23 10:40:20', 'Europe/Rome'));
    $attempts = 0;
    Http::fake(function () use (&$attempts): never {
        $attempts++;
        throw new ConnectionException('No confirmation from Telegram');
    });
    $job = new RecoverOksDelivery($opening->id, now()->toImmutable()->addHour(), (string) $opening->getRawOriginal('updated_at'));
    $job->handle(app(TelegramBotService::class));
    $job->handle(app(TelegramBotService::class));
    expect($opening->refresh()->status)->toBe('uncertain')->and($attempts)->toBe(1);
});

it('does not automatically recover OKS cards for a day with no active districts', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true, 'cache.default' => 'array']);
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Carbon::setTestNow(Carbon::parse('2026-11-23 10:40:20', 'Europe/Rome'));
    Queue::fake();
    $anchor->deliveries()->create([
        'control_type' => ScheduledControlTypes::SHIFT_OPENING, 'bot_type' => 'work',
        'status' => 'sent', 'telegram_message_id' => 77, 'sent_at' => now(),
        'scheduled_for' => now()->setTime(9, 0),
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['opening_quick' => true, 'opening_draft' => array_fill_keys(array_keys(ScheduledControlTypes::DISTRICTS), 0)],
    ]);
    $card = $anchor->deliveries()->create([
        'control_type' => 'oks_schedule', 'bot_type' => 'work',
        'status' => 'skipped', 'failure_reason' => 'oks_no_active_districts',
        'scheduled_for' => now()->setTime(9, 30),
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
    ]);
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    Queue::assertNotPushed(RecoverOksDelivery::class);
    expect($card->refresh()->status)->toBe('skipped');
});

it('recovers a missed current OKS occurrence within the opt-in window only once', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true,
        'services.telegram.oks_recovery_enabled' => true, 'services.telegram.scheduled_delivery_grace_minutes' => 5]);
    makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:39:00', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $row = TelegramScheduledMessageDelivery::query()->sole();
    expect($row->control_type)->toBe('oks_schedule')
        ->and($row->sequence_context['oks_recovery_deadline'])->toBe('2026-09-28T09:45:00+02:00');
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
});

it('does not recover a superseded OKS checkpoint', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true,
        'services.telegram.oks_recovery_enabled' => true, 'services.telegram.scheduled_delivery_grace_minutes' => 5]);
    makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-09-28 11:09:00', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    expect(TelegramScheduledMessageDelivery::query()->pluck('control_type')->all())->toBe(['oks_linen']);
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
});

it('requeues only the pre-transport skipped OKS occurrence after an opening assignment exists', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true,
        'services.telegram.oks_recovery_enabled' => true, 'services.telegram.scheduled_delivery_grace_minutes' => 5]);
    (require database_path('migrations/2026_10_21_000000_create_telegram_outbound_operations_table.php'))->up();
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    $anchor->deliveries()->create([
        'control_type' => 'oks_shift_opening', 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => '2026-09-28 09:00:00', 'telegram_message_id' => 101,
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['opening_quick' => true, 'opening_draft' => ['navigli' => 7]],
    ]);
    $row = $anchor->deliveries()->create([
        'control_type' => 'oks_schedule', 'bot_type' => 'work', 'status' => 'skipped',
        'failure_reason' => 'oks_no_active_districts', 'scheduled_for' => '2026-09-28 09:30:00',
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
    ]);
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:39:00', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    expect($row->fresh()->status)->toBe('pending')
        ->and($row->fresh()->sequence_context['recovered_without_send'])->toBeTrue();
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
});

it('requeues a stale unattempted OKS pending row but preserves its original delivery id', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true,
        'services.telegram.oks_recovery_enabled' => true, 'services.telegram.scheduled_delivery_grace_minutes' => 5]);
    (require database_path('migrations/2026_10_21_000000_create_telegram_outbound_operations_table.php'))->up();
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:30:00', 'Europe/Rome'));
    $anchor->deliveries()->create([
        'control_type' => 'oks_shift_opening', 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => '2026-09-28 09:00:00', 'telegram_message_id' => 101,
        'chat_id' => '-100000000001', 'message_thread_id' => '42',
        'sequence_context' => ['opening_quick' => true, 'opening_draft' => ['navigli' => 7]],
    ]);
    $row = $anchor->deliveries()->create([
        'control_type' => 'oks_schedule', 'bot_type' => 'work', 'status' => 'pending',
        'scheduled_for' => '2026-09-28 09:30:00',
    ]);
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:39:00', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    expect($row->fresh()->status)->toBe('pending')
        ->and($row->fresh()->chat_id)->toBe('-100000000001')
        ->and($row->fresh()->sequence_context['recovered_without_send'])->toBeTrue();
    Queue::assertPushed(DeliverScheduledTelegramMessage::class, 1);
});

it('does not requeue an OKS pending row with a recorded outbound attempt', function (): void {
    config(['services.telegram.oks_current_controls_enabled' => true,
        'services.telegram.oks_recovery_enabled' => true, 'services.telegram.scheduled_delivery_grace_minutes' => 5]);
    (require database_path('migrations/2026_10_21_000000_create_telegram_outbound_operations_table.php'))->up();
    $anchor = makeScheduledTelegramMessage(['control_type' => 'schedule_checked', 'send_time' => '09:30:00']);
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:30:00', 'Europe/Rome'));
    $row = $anchor->deliveries()->create([
        'control_type' => 'oks_schedule', 'bot_type' => 'work', 'status' => 'pending',
        'scheduled_for' => '2026-09-28 09:30:00',
    ]);
    \App\Models\TelegramOutboundOperation::query()->create([
        'operation_key' => 'scheduled_delivery:'.$row->id, 'notification_type' => 'scheduled_control',
        'method' => 'sendMessage', 'bot' => 'work', 'status' => 'uncertain', 'attempts' => 1,
    ]);
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-09-28 09:39:00', 'Europe/Rome'));
    $this->artisan('telegram:scheduled-messages-send')->assertSuccessful();
    expect($row->fresh()->status)->toBe('pending');
    Queue::assertNotPushed(DeliverScheduledTelegramMessage::class);
});
