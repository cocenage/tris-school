<?php

use App\Models\ControlResponse;
use App\Models\TelegramOutboundOperation;
use App\Models\User;
use App\Services\Telegram\ControlResponseTelegramNotifier;
use App\Services\TelegramAuthService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config([
        'services.telegram.bot_token' => 'test-work-bot-token',
        'app.url' => 'https://academy.example.test',
    ]);
    Http::preventStrayRequests();

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->string('role')->default('cleaner');
        $table->string('status')->default('approved');
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });
    Schema::create('controls', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('slug')->unique();
        $table->timestamps();
    });
    Schema::create('apartments', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    Schema::create('control_responses', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('control_id');
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->unsignedBigInteger('cleaner_id')->nullable();
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->date('cleaning_date')->nullable();
        $table->date('inspection_date')->nullable();
        $table->unsignedTinyInteger('score_percent')->nullable();
        $table->unsignedInteger('penalty_points')->default(0);
        $table->string('result_zone')->nullable();
        $table->string('status')->default('sent');
        $table->timestamp('sent_at')->nullable();
        $table->timestamps();
    });
    Schema::create('telegram_outbound_operations', function (Blueprint $table): void {
        $table->id();
        $table->string('operation_key', 190)->nullable()->unique();
        $table->string('notification_type', 80);
        $table->string('method', 40);
        $table->string('bot', 20);
        $table->string('chat_id')->nullable();
        $table->string('message_thread_id')->nullable();
        $table->string('district', 40)->nullable();
        $table->string('source_type', 100)->nullable();
        $table->string('source_id', 100)->nullable();
        $table->dateTime('scheduled_for')->nullable();
        $table->dateTime('attempted_at')->nullable();
        $table->dateTime('finished_at')->nullable();
        $table->string('status', 20)->default('pending');
        $table->unsignedBigInteger('telegram_message_id')->nullable();
        $table->unsignedInteger('error_code')->nullable();
        $table->string('error_reason', 120)->nullable();
        $table->unsignedInteger('attempts')->default(0);
        $table->timestamps();
    });

    DB::table('users')->insert([
        ['id' => 10, 'name' => '<Checker>', 'role' => 'supervisor', 'status' => 'approved', 'telegram_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ['id' => 20, 'name' => '<Recipient>', 'role' => 'cleaner', 'status' => 'approved', 'telegram_id' => '700000020', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('controls')->insert(['id' => 3, 'name' => 'Daily check', 'slug' => 'daily-check', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('apartments')->insert(['id' => 4, 'name' => '<Sample apartment>', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    foreach (['telegram_outbound_operations', 'control_responses', 'apartments', 'controls', 'users'] as $table) {
        Schema::dropIfExists($table);
    }
});

function controlCompletionFixture(?string $telegramId = '700000020', string $recipientRole = 'cleaner'): ControlResponse
{
    if ($recipientRole !== 'cleaner') {
        DB::table('users')->where('id', 20)->update(['role' => $recipientRole]);
    }
    DB::table('users')->where('id', 20)->update(['telegram_id' => $telegramId]);

    $id = DB::table('control_responses')->insertGetId([
        'control_id' => 3,
        'supervisor_id' => 10,
        'cleaner_id' => 20,
        'apartment_id' => 4,
        'cleaning_date' => '2026-11-10',
        'inspection_date' => '2026-11-10',
        'score_percent' => 82,
        'penalty_points' => 7,
        'result_zone' => 'yellow',
        'status' => ControlResponse::STATUS_SENT,
        'sent_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return ControlResponse::query()->findOrFail($id);
}

it('sends one escaped Work Bot message with a result-specific Mini App button', function (): void {
    $response = controlCompletionFixture();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200)]);

    app(ControlResponseTelegramNotifier::class)->notifyAfterCommit($response->id);

    Http::assertSent(function ($request) use ($response): bool {
        $data = $request->data();
        $markup = $data['reply_markup'] ?? [];
        if (is_string($markup)) {
            $markup = json_decode($markup, true) ?: [];
        }
        $button = data_get($markup, 'inline_keyboard.0.0');
        $url = (string) data_get($button, 'web_app.url');

        return str_contains($request->url(), '/sendMessage')
            && (string) data_get($data, 'chat_id') === '700000020'
            && str_contains((string) data_get($data, 'text'), '&lt;Checker&gt;')
            && str_contains((string) data_get($data, 'text'), '&lt;Sample apartment&gt;')
            && str_contains($url, '/login?control_response='.$response->id);
    });
    expect(TelegramOutboundOperation::query()->sole()->bot)->toBe('work')
        ->and(TelegramOutboundOperation::query()->sole()->status)->toBe('sent');
});

it('renders the saved response identifier into the Telegram Mini App auth flow', function (): void {
    $response = controlCompletionFixture();
    $this->withoutVite()
        ->get(route('landing.page', ['control_response' => $response->id]))
        ->assertOk()
        ->assertSee('control_response_id: '.$response->id, false);
});
it('does not send or reserve a notification when the recipient has no Telegram ID', function (): void {
    $response = controlCompletionFixture(null);
    Http::fake();

    app(ControlResponseTelegramNotifier::class)->notifyAfterCommit($response->id);

    Http::assertNothingSent();
    expect(TelegramOutboundOperation::query()->count())->toBe(0);
});

it('does not resend the same result to the same recipient', function (): void {
    $response = controlCompletionFixture();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 902]], 200)]);
    $notifier = app(ControlResponseTelegramNotifier::class);

    $notifier->notifyAfterCommit($response->id);
    $notifier->notifyAfterCommit($response->id);

    Http::assertSentCount(1);
    expect(TelegramOutboundOperation::query()->sole()->attempts)->toBe(1);
});

it('keeps a completed result when Telegram rejects its notification', function (): void {
    $response = controlCompletionFixture();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 500], 500)]);

    app(ControlResponseTelegramNotifier::class)->notifyAfterCommit($response->id);

    expect(ControlResponse::query()->whereKey($response->id)->exists())->toBeTrue()
        ->and(TelegramOutboundOperation::query()->sole()->status)->toBe('failed');
});

it('notifies a checked supervisor using the cleaner_id recipient without a role filter', function (): void {
    $response = controlCompletionFixture('700000020', 'supervisor');
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 903]], 200)]);

    app(ControlResponseTelegramNotifier::class)->notifyAfterCommit($response->id);

    Http::assertSent(fn ($request): bool => (string) data_get($request->data(), 'chat_id') === '700000020');
});

it('resolves the verified recipient to the exact saved result after Mini App authentication', function (): void {
    $response = controlCompletionFixture();
    $recipient = User::query()->findOrFail(20);

    expect(app(TelegramAuthService::class)->redirectRouteForControlResponse($recipient, $response->id))
        ->toBe(route('page-profile.checks.result', $response));
});
