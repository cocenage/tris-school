<?php

use App\Jobs\DeliverSalaryQuestionDecision;
use App\Models\SalaryQuestion;
use App\Models\SalaryQuestionDecision;
use App\Models\User;
use App\Services\Forms\SalaryQuestionDecisionService;
use App\Services\Forms\StaffFormTelegramService;
use App\Services\Forms\TelegramSalaryQuestionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'services.telegram.bot_token' => 'test-work-token',
        'services.telegram.bot_username' => 'TrisAcademyBot',
        'services.telegram.rich_messages_enabled' => false,
        'services.staff_forms.chat_id' => '-100123456',
        'services.staff_forms.salary_thread_id' => '25',
        'services.staff_forms.salary_telegram_decisions_enabled' => true,
        'session.driver' => 'array',
        'cache.default' => 'array',
    ]);
    DB::purge('sqlite');
    foreach ([
        '0001_01_01_000000_create_users_table.php',
        '2026_11_27_235900_add_tris_id_to_users_table.php',
        '2026_04_17_183858_create_salary_questions_table.php',
        '2026_04_27_055911_create_user_panel_accesses_table.php',
        '2026_10_21_000000_create_telegram_outbound_operations_table.php',
        '2026_11_24_220000_add_salary_question_decisions.php',
        '2026_12_13_190000_create_staff_form_attachment_syncs.php',
    ] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    Schema::table('salary_questions', function (Blueprint $table): void {
        $table->timestamp('answered_at')->nullable();
        $table->timestamp('answer_seen_at')->nullable();
    });
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake(function ($request) {
        if (str_ends_with($request->url(), '/deleteMessage') && config('testing.staff_attachment_delete_refused', false)) {
            return Http::response(['ok' => false, 'error_code' => 400, 'description' => 'message cannot be deleted'], 400);
        }
        return Http::response(['ok' => true, 'result' => ['message_id' => str_ends_with($request->url(), '/sendDocument') ? 701 : 700]], 200);
    });
    $this->employee = User::create([
        'name' => ' ', 'telegram_first_name' => 'Анна', 'telegram_last_name' => 'Иванова',
        'telegram_id' => '12345', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true,
    ]);
    $this->manager = User::create([
        'name' => 'Supervisor', 'telegram_id' => '23456', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true,
    ]);
    $this->manager->panelAccesses()->create(['panel' => 'finance', 'can_access' => true]);
    $this->otherManager = User::create([
        'name' => 'Other', 'telegram_id' => '34567', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true,
    ]);
    $this->otherManager->panelAccesses()->create(['panel' => 'finance', 'can_access' => true]);
    $this->question = SalaryQuestion::create([
        'user_id' => $this->employee->id, 'type' => 'Неправильная сумма', 'comment' => 'Не учли две уборки.',
    ])->fresh();
    $this->decisions = app(SalaryQuestionDecisionService::class);
    $this->telegram = app(TelegramSalaryQuestionService::class);
});

afterEach(function (): void {
    DB::purge('sqlite');
});

function salaryMiniAppInitData(User $actor, string $start): string
{
    $data = [
        'auth_date' => (string) now()->timestamp,
        'start_param' => $start,
        'user' => json_encode(['id' => (int) $actor->telegram_id, 'first_name' => 'Test'], JSON_THROW_ON_ERROR),
    ];
    ksort($data);
    $check = collect($data)->map(fn ($value, $key) => $key.'='.$value)->implode("\n");
    $data['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', config('services.telegram.bot_token'), 'WebAppData', true));

    return http_build_query($data);
}

it('creates one salary card with one compact review button and a non-empty employee name', function (): void {
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    expect((int) $this->question->fresh()->telegram_source_message_id)->toBe(700)
        ->and((int) $this->question->fresh()->telegram_source_thread_id)->toBe(25)
        ->and($this->question->fresh()->status)->toBe('pending');
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage')
        && str_contains($r['text'], 'Анна Иванова')
        && ! str_contains($r['text'], 'Категория:')
        && str_contains($r['reply_markup']['inline_keyboard'][0][0]['url'], 'startapp=salary_'.$this->question->id.'_review&mode=compact')
        && $r['message_thread_id'] === 25
        && $r['reply_markup']['inline_keyboard'][0][0]['text'] === 'Рассмотреть заявку'
        && count($r['reply_markup']['inline_keyboard']) === 1);
});

it('requires a comment, assigns a reviewer and rejects stale or unauthorized decisions', function (): void {
    $this->telegram->sendCreated($this->question);
    expect(fn () => $this->decisions->decide($this->question, $this->manager, 'approved', '   ', 0, 'telegram'))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->decisions->decide($this->question, $this->employee, 'approved', 'Не должен иметь доступ', 0, 'telegram'))
        ->toThrow(HttpException::class);
    $first = $this->decisions->decide($this->question, $this->manager, 'in_progress', 'Сверяем табель.', 0, 'telegram');
    expect($this->question->fresh()->status)->toBe('in_progress')
        ->and((int) $this->question->fresh()->reviewed_by)->toBe($this->manager->id)
        ->and($this->question->fresh()->answer_seen_at)->toBeNull();
    expect(fn () => $this->decisions->decide($this->question, $this->otherManager, 'rejected', 'Другое решение', 0, 'telegram'))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->decisions->decide($this->question, $this->otherManager, 'rejected', 'Другое решение', 1, 'telegram'))
        ->toThrow(ValidationException::class);
    $second = $this->decisions->decide($this->question, $this->manager, 'approved', 'Добавим к выплате.', 1, 'telegram');
    $same = $this->decisions->decide($this->question, $this->manager, 'approved', 'Добавим к выплате.', 1, 'telegram');
    expect($same->id)->toBe($second->id)
        ->and(SalaryQuestionDecision::query()->count())->toBe(2)
        ->and($this->question->fresh()->status)->toBe('approved')
        ->and($this->question->fresh()->admin_comment)->toBe('Добавим к выплате.')
        ->and($first->fresh()->card_sync_status)->toBe('superseded');
    Queue::assertPushed(DeliverSalaryQuestionDecision::class);
});

it('delivers a decision once and edits the original card without adding another group message', function (): void {
    $this->telegram->sendCreated($this->question);
    $decision = $this->decisions->decide($this->question, $this->manager, 'rejected', 'Всё уже учтено.', 0, 'telegram');
    $job = new DeliverSalaryQuestionDecision($decision->id);
    $job->handle($this->telegram);
    $job->handle($this->telegram);
    expect($decision->fresh()->delivery_status)->toBe('sent')
        ->and($decision->fresh()->card_sync_status)->toBe('synced');
    $dm = Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && (string) $r['chat_id'] === '12345');
    expect($dm->count())->toBe(1);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/editMessageText')
        && (string) $r['chat_id'] === '-100123456'
        && (int) $r['message_id'] === 700
        && str_contains($r['text'], 'Отказано')
        && str_contains($r['text'], 'Всё уже учтено.')
        && count($r['reply_markup']['inline_keyboard']) === 1);
});

it('does not resend a decision with an ambiguous delivery outcome', function (): void {
    $this->telegram->sendCreated($this->question);
    $decision = $this->decisions->decide($this->question, $this->manager, 'approved', 'Исправим начисления.', 0, 'telegram');
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(fn ($r) => str_ends_with($r->url(), '/sendMessage')
        ? Http::response(['ok' => false], 503)
        : Http::response(['ok' => true, 'result' => ['message_id' => 700]], 200));
    $job = new DeliverSalaryQuestionDecision($decision->id);
    $job->handle($this->telegram);
    $job->handle($this->telegram);
    expect($decision->fresh()->delivery_status)->toBe('uncertain')
        ->and($this->question->fresh()->status)->toBe('approved')
        ->and(Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage'))->count())->toBe(1);
});

it('authorizes the compact form only for the signed action and refuses a cleaner', function (): void {
    $this->telegram->sendCreated($this->question);
    $start = 'salary_'.$this->question->id.'_approve';
    $this->postJson(route('telegram.auth'), ['init_data' => salaryMiniAppInitData($this->employee, $start)])->assertForbidden();
    $this->postJson(route('telegram.auth'), ['init_data' => salaryMiniAppInitData($this->manager, $start)])
        ->assertOk()->assertJsonPath('redirect', route('salary.decision.show', [$this->question, 'approve']));
    $this->get(route('salary.decision.show', [$this->question, 'approve']))->assertOk()->assertSee('Что будет сделано?');
    $this->get(route('salary.decision.show', [$this->question, 'reject']))->assertForbidden();
    $this->postJson(route('salary.decision.store', [$this->question, 'reject']), ['version' => 0, 'comment' => 'Отказать'])->assertForbidden();
    $this->postJson(route('salary.decision.store', [$this->question, 'approve']), ['version' => 0, 'comment' => '   '])->assertUnprocessable();
    $this->post(route('salary.decision.store', [$this->question, 'approve']), ['version' => 0, 'comment' => 'Будет исправлено.'])->assertOk()->assertSee('Решение сохранено');
    expect($this->question->fresh()->status)->toBe('approved');
});

it('does not open a compact salary form for a supervisor without financial access', function (): void {
    $this->telegram->sendCreated($this->question);
    $this->manager->panelAccesses()->delete();
    $this->postJson(route('telegram.auth'), [
        'init_data' => salaryMiniAppInitData($this->manager, 'salary_'.$this->question->id.'_work'),
    ])->assertForbidden();
    expect($this->question->fresh()->status)->toBe('pending');
});

it('keeps legacy statuses and legacy sending unchanged when the pilot is disabled', function (): void {
    config(['services.staff_forms.salary_telegram_decisions_enabled' => false]);
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    expect($this->question->fresh()->telegram_source_message_id)->toBeNull()
        ->and($this->question->fresh()->decision_version)->toBe(0)
        ->and(SalaryQuestionDecision::query()->count())->toBe(0);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && str_contains($r['text'], 'Новый вопрос по зарплате'));
});


it('opens a single review entry and still validates role and decision version', function (): void {
    $this->telegram->sendCreated($this->question);
    $start = 'salary_'.$this->question->id.'_review';
    $this->postJson(route('telegram.auth'), ['init_data' => salaryMiniAppInitData($this->employee, $start)])->assertForbidden();
    $this->postJson(route('telegram.auth'), ['init_data' => salaryMiniAppInitData($this->manager, $start)])
        ->assertOk()->assertJsonPath('redirect', route('salary.decision.show', [$this->question, 'review']));
    $this->get(route('salary.decision.show', [$this->question, 'review']))
        ->assertOk()->assertSee('Решить вопрос')->assertSee('Взять в работу')->assertSee('Отказать');
    $this->get(route('salary.decision.show', [$this->question, 'work']))->assertOk();
    $this->post(route('salary.decision.store', [$this->question, 'work']), ['version' => 0, 'comment' => 'Проверяем начисления.'])->assertOk();
    $this->get(route('salary.decision.show', [$this->question, 'review']))->assertStatus(409);
});

it('prefers accepted FCM to the Telegram DM while updating the forum card', function (): void {
    config(['mobile_push.enabled' => true, 'mobile_push.request_notifications' => true]);
    (require database_path('migrations/2026_11_28_000200_create_mobile_push_tables.php'))->up();
    DB::table('mobile_push_devices')->insert([
        'user_id' => $this->employee->id, 'token_hash' => hash('sha256', 'employee-token'),
        'token' => \Illuminate\Support\Facades\Crypt::encryptString('employee-token'),
        'session_hash' => str_repeat('a', 64), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->mock(\App\Services\MobilePush\FcmTransport::class, function ($mock) {
        $mock->shouldReceive('sendNotification')->once()->andReturn(['status' => 'accepted', 'error' => null]);
    });
    $this->telegram->sendCreated($this->question);
    $decision = $this->decisions->decide($this->question, $this->manager, 'approved', 'Конфиденциальный ответ.', 0, 'telegram');
    $job = new DeliverSalaryQuestionDecision($decision->id);
    $job->handle($this->telegram);
    $job->handle($this->telegram);
    expect($decision->fresh()->delivery_status)->toBe('push_accepted')
        ->and($decision->fresh()->card_sync_status)->toBe('synced')
        ->and(DB::table('mobile_push_notifications')->count())->toBe(1)
        ->and(Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && (string) $r['chat_id'] === '12345')->count())->toBe(0);
});


it('falls back to one Telegram DM if FCM explicitly rejects the request notification', function (): void {
    config(['mobile_push.enabled' => true, 'mobile_push.request_notifications' => true]);
    (require database_path('migrations/2026_11_28_000200_create_mobile_push_tables.php'))->up();
    DB::table('mobile_push_devices')->insert([
        'user_id' => $this->employee->id, 'token_hash' => hash('sha256', 'employee-token'),
        'token' => \Illuminate\Support\Facades\Crypt::encryptString('employee-token'),
        'session_hash' => str_repeat('b', 64), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->mock(\App\Services\MobilePush\FcmTransport::class, function ($mock) {
        $mock->shouldReceive('sendNotification')->once()->andReturn(['status' => 'failed', 'error' => 'UNREGISTERED']);
    });
    $this->telegram->sendCreated($this->question);
    $decision = $this->decisions->decide($this->question, $this->manager, 'approved', 'Начисления проверены.', 0, 'telegram');
    $job = new DeliverSalaryQuestionDecision($decision->id);
    $job->handle($this->telegram);
    $job->handle($this->telegram);
    expect($decision->fresh()->delivery_status)->toBe('sent')
        ->and(DB::table('mobile_push_notifications')->count())->toBe(1)
        ->and(Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && (string) $r['chat_id'] === '12345')->count())->toBe(1);
});

it('allows an administrator to correct a final salary decision in Academy only', function (): void {
    $this->telegram->sendCreated($this->question);
    $first = $this->decisions->decide($this->question, $this->manager, 'approved', 'Исправим.', 0, 'telegram');
    $admin = User::create(['name' => 'Admin', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    expect(fn () => $this->decisions->decide($this->question, $this->manager, 'rejected', 'Уточнили.', 1, 'filament'))
        ->toThrow(ValidationException::class);
    $second = $this->decisions->decide($this->question, $admin, 'rejected', 'Уточнили.', 1, 'filament');
    expect($second->version)->toBe(2)
        ->and($first->fresh()->status)->toBe('approved')
        ->and($this->question->fresh()->status)->toBe('rejected');
    expect($this->decisions->canOpenTelegram($this->question->fresh(), $this->manager))->toBeFalse();
});

it('queues each file of a compact salary question and records one upload per file', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    $files = [
        ['name' => 'receipt.pdf', 'path' => 'staff-forms/salary/receipt.pdf', 'mime' => 'application/pdf', 'size' => 4],
        ['name' => 'video.mp4', 'path' => 'staff-forms/salary/video.mp4', 'mime' => 'video/mp4', 'size' => 4],
        ['name' => 'photo.jpg', 'path' => 'staff-forms/salary/photo.jpg', 'mime' => 'image/jpeg', 'size' => 4],
    ];
    foreach ($files as $file) {
        \Illuminate\Support\Facades\Storage::disk('public')->put($file['path'], 'test');
    }
    $this->question->update(['attachments' => $files]);
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    Queue::assertPushed(\App\Jobs\DeliverStaffFormAttachment::class, 3);
    foreach ($files as $file) {
        $job = new \App\Jobs\DeliverStaffFormAttachment('salary', $this->question->id, \App\Jobs\DeliverStaffFormAttachment::fingerprint($file));
        $job->handle(app(\App\Services\Telegram\TelegramOutboundMonitor::class));
        $job->handle(app(\App\Services\Telegram\TelegramOutboundMonitor::class));
    }
    Http::assertSentCount(4);
    foreach (['sendPhoto', 'sendVideo', 'sendDocument'] as $method) {
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/'.$method));
    }
    expect(\App\Models\TelegramOutboundOperation::query()->where('notification_type', 'staff_form_attachment')->where('status', 'sent')->count())->toBe(3);
});

it('saves a salary decision before Telegram creates the source card', function (): void {
    $decision = $this->decisions->decide($this->question, $this->manager, 'approved', 'Исправим.', 0, 'filament');
    expect($this->question->fresh()->status)->toBe('approved')->and($this->question->fresh()->telegram_source_message_id)->toBeNull();
    $this->telegram->sendCreated($this->question);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendMessage')
        && str_contains($request['text'], 'Исправим.') && str_contains($request['text'], 'Одобрено'));
    expect($decision->fresh()->card_sync_status)->toBe('pending');
});

it('allows authorized reviewers and the owner to download a staff-form attachment', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    \Illuminate\Support\Facades\Storage::disk('public')->put('staff-forms/salary/receipt.pdf', 'test');
    $this->question->update(['attachments' => [
        ['name' => 'receipt.pdf', 'path' => 'staff-forms/salary/receipt.pdf', 'mime' => 'application/pdf', 'size' => 4],
    ]]);
    $url = route('staff-form.attachment', ['salary', $this->question->id, 0]);
    $this->actingAs($this->manager)->get($url)->assertOk()->assertDownload('receipt.pdf');
    $this->actingAs($this->employee)->get($url)->assertOk()->assertDownload('receipt.pdf');
    $other = User::create(['name' => 'Other cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)->get($url)->assertForbidden();
});

it('recovers missing queued attachments after a partial queue failure', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    \Illuminate\Support\Facades\Storage::disk('public')->put('staff-forms/salary/a.pdf', 'test');
    $file = ['name' => 'a.pdf', 'path' => 'staff-forms/salary/a.pdf', 'mime' => 'application/pdf', 'size' => 4];
    $this->question->update(['attachments' => [$file]]);
    // Simulate a crash after the manifest and card were saved but before the file was queued.
    $sync = \App\Models\StaffFormAttachmentSync::query()->create(['kind' => 'salary', 'request_id' => $this->question->id, 'next_attempt_at' => now()]);
    $this->telegram->sendCreated($this->question);
    expect($sync->fresh()->state)->toBe('pending');
    (new \App\Jobs\ReconcileStaffFormAttachments($sync->id))->handle(app(\App\Services\Telegram\TelegramOutboundMonitor::class));
    Queue::assertPushed(\App\Jobs\DeliverStaffFormAttachment::class, 1);
    $job = new \App\Jobs\DeliverStaffFormAttachment('salary', $this->question->id, \App\Jobs\DeliverStaffFormAttachment::fingerprint($file));
    $job->handle(app(\App\Services\Telegram\TelegramOutboundMonitor::class));
    (new \App\Jobs\ReconcileStaffFormAttachments($sync->id))->handle(app(\App\Services\Telegram\TelegramOutboundMonitor::class));
    expect($sync->fresh()->state)->toBe('synced');
});

it('audits removal and deletes only the linked old attachment', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    \Illuminate\Support\Facades\Storage::disk('public')->put('staff-forms/salary/old.pdf', 'test');
    $file = ['name' => 'old.pdf', 'path' => 'staff-forms/salary/old.pdf', 'mime' => 'application/pdf', 'size' => 4];
    $this->question->update(['attachments' => [$file]]);
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    $monitor = app(\App\Services\Telegram\TelegramOutboundMonitor::class);
    (new \App\Jobs\DeliverStaffFormAttachment('salary', $this->question->id, \App\Jobs\DeliverStaffFormAttachment::fingerprint($file)))->handle($monitor);
    $admin = User::create(['name' => 'Admin', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $url = route('staff-form.attachments.store', ['salary', $this->question->id]);
    $payload = ['hash' => \App\Services\Forms\StaffFormAttachmentSyncService::manifestHash([$file]), 'remove' => [0], 'reason' => 'Неверный документ'];
    $this->actingAs($this->manager)->post($url, $payload)->assertForbidden();
    $this->actingAs($admin)->post($url, $payload)->assertRedirect();
    expect($this->question->fresh()->attachments)->toBe([])
        ->and(DB::table('staff_form_attachment_changes')->count())->toBe(1);
    $this->actingAs($admin)->post($url, $payload)->assertSessionHasErrors('files');
    $sync = \App\Services\Forms\StaffFormAttachmentSyncService::find('salary', $this->question->id);
    $job = new \App\Jobs\ReconcileStaffFormAttachments($sync->id);
    $job->handle($monitor);
    $job->handle($monitor);
    $job->handle($monitor);
    expect($sync->fresh()->state)->toBe('synced');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/deleteMessage') && (int) $request['message_id'] === 701);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/deleteMessage') && (int) $request['message_id'] === 700);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/editMessageText') && ! str_contains($request['text'], 'Прикреплено файлов'));
    \Illuminate\Support\Facades\Storage::disk('public')->assertExists($file['path']);
});

it('does not resend an attachment with an ambiguous delivery receipt', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    \Illuminate\Support\Facades\Storage::disk('public')->put('staff-forms/salary/a.pdf', 'test');
    $file = ['name' => 'a.pdf', 'path' => 'staff-forms/salary/a.pdf', 'mime' => 'application/pdf', 'size' => 4];
    $this->question->update(['attachments' => [$file]]);
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    $key = 'staff-attachment:salary:'.$this->question->id.':'.\App\Jobs\DeliverStaffFormAttachment::fingerprint($file);
    \App\Models\TelegramOutboundOperation::query()->create([
        'operation_key' => $key, 'notification_type' => 'staff_form_attachment', 'method' => 'sendDocument',
        'bot' => 'work', 'chat_id' => '-100123456', 'message_thread_id' => '25',
        'source_type' => 'SalaryQuestion', 'source_id' => (string) $this->question->id, 'status' => 'uncertain',
    ]);
    $sync = \App\Services\Forms\StaffFormAttachmentSyncService::find('salary', $this->question->id);
    (new \App\Jobs\ReconcileStaffFormAttachments($sync->id))->handle(app(\App\Services\Telegram\TelegramOutboundMonitor::class));
    expect($sync->fresh()->state)->toBe('attention');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/sendDocument'));
});

it('replaces an attachment in Academy and reports Telegram deletion refusal without losing the new file', function (): void {
    \Illuminate\Support\Facades\Storage::fake('public');
    \Illuminate\Support\Facades\Storage::disk('public')->put('staff-forms/salary/old.pdf', 'test');
    $file = ['name' => 'old.pdf', 'path' => 'staff-forms/salary/old.pdf', 'mime' => 'application/pdf', 'size' => 4];
    $this->question->update(['attachments' => [$file]]);
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    $monitor = app(\App\Services\Telegram\TelegramOutboundMonitor::class);
    (new \App\Jobs\DeliverStaffFormAttachment('salary', $this->question->id, \App\Jobs\DeliverStaffFormAttachment::fingerprint($file)))->handle($monitor);
    $admin = User::create(['name' => 'Admin', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($admin)->post(route('staff-form.attachments.store', ['salary', $this->question->id]), [
        'hash' => \App\Services\Forms\StaffFormAttachmentSyncService::manifestHash([$file]), 'remove' => [0],
        'files' => [\Illuminate\Http\UploadedFile::fake()->create('new.pdf', 5, 'application/pdf')], 'reason' => 'Исправлен документ',
    ])->assertRedirect();
    $new = $this->question->fresh()->attachments[0];
    expect($new['name'])->toBe('new.pdf')->and($new['path'])->not->toBe($file['path']);
    \Illuminate\Support\Facades\Storage::disk('public')->assertExists($new['path']);
    $sync = \App\Services\Forms\StaffFormAttachmentSyncService::find('salary', $this->question->id);
    $job = new \App\Jobs\ReconcileStaffFormAttachments($sync->id);
    $job->handle($monitor);
    // Telegram refuses deletion of the older copy. The new file can still be uploaded.
    config(['testing.staff_attachment_delete_refused' => true]);
    $job->handle($monitor);
    (new \App\Jobs\DeliverStaffFormAttachment('salary', $this->question->id, \App\Jobs\DeliverStaffFormAttachment::fingerprint($new)))->handle($monitor);
    $job->handle($monitor);
    expect($sync->fresh()->state)->toBe('attention')->and($sync->fresh()->last_error)->toBe('delete_refused');
    expect($this->question->fresh()->attachments[0]['name'])->toBe('new.pdf');
    \Illuminate\Support\Facades\Storage::disk('public')->assertExists($file['path']);
    config(['testing.staff_attachment_delete_refused' => false]);
});

it('does not adopt or resend attachments belonging to a historical card', function (): void {
    $this->telegram->sendCreated($this->question);
    app(StaffFormTelegramService::class)->sendSalaryQuestion($this->question);
    expect(\App\Services\Forms\StaffFormAttachmentSyncService::find('salary', $this->question->id))->toBeNull();
    Queue::assertNotPushed(\App\Jobs\DeliverStaffFormAttachment::class);
    Http::assertSentCount(1);
});
