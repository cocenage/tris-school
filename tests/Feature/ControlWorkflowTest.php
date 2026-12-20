<?php

use App\Filament\Resources\ControlResponses\Pages\ListControlResponses;
use App\Jobs\SendControlCompletionNotification;
use App\Models\Control;
use App\Models\ControlCompletionNotification;
use App\Models\ControlResponse;
use App\Models\ControlResponseDraft;
use App\Models\FocusV2MediaUpload;
use App\Models\User;
use App\Services\Controls\ControlCompletionNotificationService;
use App\Services\Controls\ControlRunManager;
use App\Services\Controls\ControlSchema;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOutboundMonitor;
use App\Services\TelegramMiniAppService;
use App\Services\UserApplicationBadgeService;
use Filament\Facades\Filament;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    foreach (['control_draft_recommendation_media', 'control_recommendation_media', 'control_recommendation_drafts', 'focus_v2_media_uploads', 'control_completion_notifications', 'activity_log', 'control_responses', 'control_response_drafts', 'apartments', 'controls', 'user_panel_accesses', 'users'] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('tris_id', 8)->nullable()->unique();
        $table->string('name')->nullable();
        $table->string('role')->default('cleaner');
        $table->string('status')->default('approved');
        $table->boolean('is_active')->default(true);
        $table->string('telegram_avatar_path')->nullable();
        $table->string('telegram_username')->nullable();
        $table->string('telegram_first_name')->nullable();
        $table->string('telegram_last_name')->nullable();
        $table->string('telegram_photo_url')->nullable();
        $table->timestamp('telegram_last_auth_at')->nullable();
        $table->string('telegram_login_source')->nullable();
        $table->timestamp('last_login_at')->nullable();
        $table->string('email')->nullable();
        $table->string('password')->nullable();
        $table->string('remember_token')->nullable();
        $table->string('telegram_id')->nullable();
        $table->timestamps();
    });

    Schema::create('user_panel_accesses', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('panel');
        $table->boolean('can_access')->default(false);
        $table->timestamps();
    });

    Schema::create('controls', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('name');
        $table->string('slug')->unique();
        $table->json('main')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    Schema::create('apartments', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('image')->nullable();
        $table->boolean('is_active')->default(true);
        $table->unsignedInteger('sort_order')->default(0);
        $table->timestamps();
    });

    Schema::create('control_response_drafts', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('control_id');
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->unsignedBigInteger('cleaner_id')->nullable();
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->boolean('is_assigned')->default(false);
        $table->string('previous_cleaner')->nullable();
        $table->date('cleaning_date')->nullable();
        $table->date('inspection_date')->nullable();
        $table->text('comment')->nullable();
        $table->json('responses')->nullable();
        $table->json('schema_snapshot')->nullable();
        $table->string('schema_version', 64)->nullable();
        $table->uuid('run_id')->nullable()->unique();
        $table->unsignedInteger('revision')->default(0);
        $table->string('state', 20)->default('active');
        $table->timestamps();
    });

    Schema::create('control_responses', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('control_id');
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->unsignedBigInteger('cleaner_id')->nullable();
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->boolean('is_assigned')->default(false);
        $table->string('previous_cleaner')->nullable();
        $table->date('cleaning_date')->nullable();
        $table->date('inspection_date')->nullable();
        $table->text('comment')->nullable();
        $table->json('responses')->nullable();
        $table->json('schema_snapshot')->nullable();
        $table->string('schema_version', 64)->nullable();
        $table->uuid('submission_token')->nullable()->unique();
        $table->unsignedInteger('total_points')->default(0);
        $table->unsignedInteger('max_points')->default(0);
        $table->unsignedTinyInteger('score_percent')->default(0);
        $table->unsignedInteger('penalty_points')->default(0);
        $table->unsignedInteger('errors_count')->default(0);
        $table->boolean('has_critical_failure')->default(false);
        $table->string('result_zone')->nullable();
        $table->text('result_zone_reason')->nullable();
        $table->string('status')->default('sent');
        $table->timestamp('sent_at')->nullable();
        $table->timestamps();
    });

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->string('subject_type')->nullable();
        $table->unsignedBigInteger('subject_id')->nullable();
        $table->string('causer_type')->nullable();
        $table->unsignedBigInteger('causer_id')->nullable();
        $table->json('properties')->nullable();
        $table->string('event')->nullable();
        $table->uuid('batch_uuid')->nullable();
        $table->timestamps();
    });

    Schema::create('focus_v2_media_uploads', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->unsignedBigInteger('control_id');
        $table->unsignedBigInteger('supervisor_id');
        $table->unsignedBigInteger('draft_id');
        $table->unsignedBigInteger('control_response_id')->nullable();
        $table->uuid('run_id');
        $table->string('schema_version', 64);
        $table->unsignedInteger('room_index');
        $table->unsignedInteger('question_index');
        $table->string('original_name', 180);
        $table->string('declared_mime', 100);
        $table->unsignedBigInteger('size_bytes');
        $table->unsignedInteger('chunk_bytes');
        $table->unsignedInteger('total_chunks');
        $table->string('status', 20)->default('pending');
        $table->string('stored_path')->nullable();
        $table->string('actual_mime', 100)->nullable();
        $table->timestamps();
    });

    Schema::create('control_completion_notifications', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('control_response_id')->unique();
        $table->unsignedBigInteger('recipient_user_id')->nullable();
        $table->string('status')->default('pending');
        $table->unsignedInteger('attempts')->default(0);
        $table->unsignedBigInteger('telegram_message_id')->nullable();
        $table->string('last_error', 100)->nullable();
        $table->timestamp('last_attempt_at')->nullable();
        $table->timestamp('next_attempt_at')->nullable();
        $table->timestamp('last_dispatched_at')->nullable();
        $table->timestamp('sent_at')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    foreach (['control_draft_recommendation_media', 'control_recommendation_media', 'control_recommendation_drafts', 'focus_v2_media_uploads', 'control_completion_notifications', 'activity_log', 'control_responses', 'control_response_drafts', 'apartments', 'controls', 'user_panel_accesses', 'users'] as $table) {
        Schema::dropIfExists($table);
    }
});

function controlWorkflowSchema(): array
{
    return [[
        'title' => 'Вход',
        'items' => [[
            'question' => 'Ключи на месте?',
            'answer_type' => 'options',
            'answer_options_scored' => [
                ['value' => 'yes', 'label' => 'Да', 'points' => 1],
                ['value' => 'no', 'label' => 'Нет', 'points' => 0],
            ],
        ]],
    ]];
}

function mountControlWorkflow(): array
{
    $supervisor = User::create(['name' => 'Supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $cleaner = User::create(['name' => 'Cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $apartment = DB::table('apartments')->insertGetId(['name' => 'Apartment', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $control = Control::create(['name' => 'Control', 'slug' => 'control-workflow', 'main' => controlWorkflowSchema(), 'is_active' => true]);

    test()->actingAs($supervisor);

    return [$supervisor, $cleaner, $apartment, $control];
}

function createControlCompletionNotificationFixture(): array
{
    Queue::fake();
    [, $cleaner, $apartment] = mountControlWorkflow();
    $cleaner->forceFill(['telegram_id' => 'test-recipient-chat'])->save();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    return [
        ControlResponse::query()->sole(),
        ControlCompletionNotification::query()->sole(),
        $cleaner,
    ];
}

function signedControlResultStartData(string $telegramId, string $startParam, string $botToken, ?int $authDate = null): string
{
    $data = [
        'auth_date' => (string) ($authDate ?? now()->timestamp),
        'start_param' => $startParam,
        'user' => json_encode(['id' => (int) $telegramId, 'first_name' => 'Test'], JSON_THROW_ON_ERROR),
    ];
    ksort($data);
    $check = collect($data)->map(fn (string $value, string $key): string => $key.'='.$value)->implode("\n");
    $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
    $data['hash'] = hash_hmac('sha256', $check, $secret);

    return http_build_query($data);
}

it('boots the isolated Focus V2 API for active supervisors without changing existing controls', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();

    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('viewer.id', $supervisor->id)
        ->assertJsonPath('control.id', $control->id)
        ->assertJsonPath('control.schema_version', (new ControlSchema($control->id, controlWorkflowSchema()))->version())
        ->assertJsonPath('rooms.0.items.0.question', 'Ключи на месте?')
        ->assertJsonPath('answers.0.0.selected', '')
        ->assertJsonPath('run.draft_id', null)
        ->assertJsonPath('run.revision', 0)
        ->assertJsonPath('run.schema_conflict', false)
        ->assertJsonFragment(['name' => 'Cleaner']);

    expect(ControlResponseDraft::count())->toBe(0)
        ->and(ControlResponse::count())->toBe(0);
});

it('keeps empty rooms and associative question indexes aligned through Focus V2 bootstrap and save', function (): void {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $rooms = [
        ['title' => 'Пустая комната', 'is_optional' => true, 'items' => []],
        ['title' => 'Вход', 'items' => [7 => controlWorkflowSchema()[0]['items'][0]]],
    ];
    $control->update(['main' => $rooms]);
    $boot = $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('rooms.0.items', [])
        ->assertJsonPath('rooms.1.items.0.question', 'Ключи на месте?')
        ->assertJsonPath('answers.0', [])
        ->assertJsonPath('answers.1.0.selected', '')
        ->json();

    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $payload['run_id'] = $boot['run']['id'];
    $payload['schema_version'] = $boot['control']['schema_version'];
    $payload['answers'] = $boot['answers'];
    $payload['answers'][1][0]['selected'] = 'yes';
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)
        ->assertOk()->assertJsonPath('run.revision', 1);

    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('answers.0', [])
        ->assertJsonPath('answers.1.0.selected', 'yes');
});

it('restores a matching Focus V2 draft without exposing file system paths', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $schema = new ControlSchema($control->id, controlWorkflowSchema());
    $runId = (string) Str::uuid();
    $draft = ControlResponseDraft::create([
        'control_id' => $control->id,
        'supervisor_id' => $supervisor->id,
        'cleaner_id' => $cleaner->id,
        'apartment_id' => $apartment,
        'run_id' => $runId,
        'revision' => 3,
        'state' => 'active',
        'schema_snapshot' => controlWorkflowSchema(),
        'schema_version' => $schema->version(),
        'responses' => $schema->attachQuestionIds([[[
            'selected' => 'yes', 'custom' => '', 'media' => [[
                'disk' => 'local', 'path' => 'controls/'.$control->id.'/2026/11/image.jpg',
                'original_name' => 'image.jpg', 'mime' => 'image/jpeg', 'size' => 100,
            ]],
        ]]]),
    ]);

    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('run.id', $runId)
        ->assertJsonPath('run.draft_id', $draft->id)
        ->assertJsonPath('run.revision', 3)
        ->assertJsonPath('answers.0.0.selected', 'yes')
        ->assertJsonPath('media.0.0.0.name', 'image.jpg')
        ->assertJsonMissingPath('answers.0.0.media')
        ->assertDontSee('controls/'.$control->id.'/2026/11/image.jpg');
});

it('isolates conflicting Focus V2 drafts and refuses unauthorized actors', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $draft = ControlResponseDraft::create([
        'control_id' => $control->id,
        'supervisor_id' => $supervisor->id,
        'run_id' => (string) Str::uuid(),
        'revision' => 2,
        'state' => 'active',
        'schema_version' => str_repeat('0', 64),
        'responses' => [[['selected' => 'yes']]],
    ]);

    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('run.schema_conflict', true)
        ->assertJsonPath('run.conflicted_draft_id', $draft->id)
        ->assertJsonPath('run.reset_identity.draft_id', $draft->id)
        ->assertJsonPath('run.reset_identity.run_id', $draft->run_id)
        ->assertJsonPath('run.reset_identity.expected_revision', 2)
        ->assertJsonPath('run.draft_id', null)
        ->assertJsonPath('answers.0.0.selected', '');

    $this->actingAs($cleaner)->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertForbidden();
    $supervisor->forceFill(['is_active' => false])->save();
    $this->actingAs($supervisor)->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertForbidden();
});

it('hides every Focus V2 page and API endpoint when preview is disabled', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    config()->set('focus-v2.enabled', false);
    $this->withoutVite();

    $this->get(route('page-checks.control.focus-v2'))->assertNotFound();
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertNotFound();
    $this->postJson(route('page-checks.control.focus-v2.draft'), [])->assertNotFound();
    $this->postJson(route('page-checks.control.focus-v2.submit'), [])->assertNotFound();
    $this->postJson(route('page-checks.control.focus-v2.media.start'), [])->assertNotFound();

    // A disabled experimental UI must not affect the production Focus route.
    expect(route('page-checks.control.focus'))->toContain('/checks/control/focus');
});

it('serves Vue Focus V2 in production to eligible supervisors and keeps its rollback switch', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    config()->set('focus-v2.enabled', true);
    $this->withoutVite();
    $environment = app()->environment();

    try {
        // Switching APP_ENV inside a test enables Laravel's normal production
        // CSRF middleware (419) before route/controller authorization.
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        app()->detectEnvironment(fn (): string => 'production');
        $this->get(route('page-checks.control.focus-v2'))
            ->assertOk()->assertSee('id="focus-v2-app"', false);
        $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
            ->assertOk()->assertJsonPath('viewer.id', $supervisor->id);
        $this->postJson(route('page-checks.control.focus-v2.draft'), [])
            ->assertUnprocessable();
        $this->actingAs($cleaner)->get(route('page-checks.control.focus-v2'))
            ->assertForbidden();
        $this->actingAs($supervisor);
        config()->set('focus-v2.enabled', false);
        $this->get(route('page-checks.control.focus-v2'))->assertNotFound();
        $this->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertNotFound();
        $this->postJson(route('page-checks.control.focus-v2.draft'), [])->assertNotFound();
    } finally {
        app()->detectEnvironment(fn (): string => $environment);
    }
});

it('keeps the Focus landing card feature-gated with a Classic fallback', function (): void {
    // This lightweight source contract avoids pulling unrelated navigation
    // badge tables into the isolated ControlWorkflowTest SQLite fixture.
    // Runtime route authorization and rollback are exercised above.
    $markup = file_get_contents(resource_path('views/components/⚡page-checks.blade.php'));

    expect($markup)->toContain("config('focus-v2.enabled')")
        ->toContain("'page-checks.control.focus-v2' : 'page-checks.control.focus'")
        ->toContain("['control', \$controlRoute, 'Контроль']")
        ->toContain('route($route)')
        ->toContain('$manager = auth()->user()->canViewAllStaffActivity()')
        ->toContain('@if($manager)');
});

it('serves the experimental Vue Focus page only to active supervisors and admins', function (): void {
    [$supervisor, $cleaner] = mountControlWorkflow();
    $this->withoutVite();
    $route = route('page-checks.control.focus-v2');

    $this->get($route)
        ->assertOk()
        ->assertSee('id="focus-v2-app"', false)
        ->assertSee('Focus Control V2');

    $this->actingAs($cleaner)->get($route)->assertForbidden();
    $supervisor->forceFill(['is_active' => false])->save();
    $this->actingAs($supervisor)->get($route)->assertRedirect(route('access.rejected'));
});

function focusV2DraftSavePayload(Control $control, User $cleaner, int $apartment): array
{
    return [
        'control_id' => $control->id,
        'run_id' => (string) Str::uuid(),
        'schema_version' => (new ControlSchema($control->id, controlWorkflowSchema()))->version(),
        'draft_id' => null,
        'expected_revision' => 0,
        'setup' => [
            'cleaner_id' => $cleaner->id,
            'apartment_id' => $apartment,
            'is_assigned' => false,
            'previous_cleaner' => '',
            'cleaning_date' => '2026-11-23',
            'inspection_date' => '2026-11-23',
            'comment' => '',
        ],
        'answers' => [[[
            'selected' => 'yes',
            'custom' => '',
            'corrective' => ['repeats' => null, 'action' => '', 'recheck' => null],
        ]]],
    ];
}

it('saves Focus V2 answers independently and restores them via bootstrap', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);

    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)
        ->assertOk()
        ->assertJsonPath('run.revision', 1)
        ->assertJsonPath('run.id', $payload['run_id'])
        ->assertJsonPath('replayed', false);

    $draft = ControlResponseDraft::query()->sole();
    expect($draft->supervisor_id)->toBe($supervisor->id)
        ->and($draft->schema_version)->toBe($payload['schema_version'])
        ->and(data_get($draft->responses, '0.0.selected'))->toBe('yes')
        ->and(data_get($draft->responses, '0.0.question_id'))->toBeString()
        ->and(ControlResponse::count())->toBe(0);

    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('run.id', $payload['run_id'])
        ->assertJsonPath('run.draft_id', $draft->id)
        ->assertJsonPath('run.revision', 1)
        ->assertJsonPath('answers.0.0.selected', 'yes');
});

it('replays an exact Focus V2 save without writing a second revision', function (): void {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $route = route('page-checks.control.focus-v2.draft');

    $this->postJson($route, $payload)->assertOk()->assertJsonPath('run.revision', 1);
    $this->postJson($route, $payload)
        ->assertOk()
        ->assertJsonPath('replayed', true)
        ->assertJsonPath('run.revision', 1);

    expect(ControlResponseDraft::count())->toBe(1)
        ->and(ControlResponseDraft::sole()->revision)->toBe(1);
});

it('rejects stale Focus V2 saves and accepts the current revision', function (): void {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $route = route('page-checks.control.focus-v2.draft');

    $this->postJson($route, $payload)->assertOk();
    $draft = ControlResponseDraft::sole();
    $payload['draft_id'] = $draft->id;
    $payload['answers'][0][0]['selected'] = 'no';

    $this->postJson($route, $payload)
        ->assertStatus(409)
        ->assertJsonPath('error', 'revision_conflict')
        ->assertJsonPath('current_revision', 1);

    $payload['expected_revision'] = 1;
    $this->postJson($route, $payload)->assertOk()->assertJsonPath('run.revision', 2);
    $this->postJson($route, $payload)->assertOk()->assertJsonPath('replayed', true);

    $stale = $payload;
    $stale['expected_revision'] = 0;
    $stale['answers'][0][0]['selected'] = 'yes';
    $this->postJson($route, $stale)->assertStatus(409);
    expect(ControlResponseDraft::sole()->revision)->toBe(2)
        ->and(data_get(ControlResponseDraft::sole()->responses, '0.0.selected'))->toBe('no');
});

it('preserves server-owned media and rejects browser supplied media paths', function (): void {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $route = route('page-checks.control.focus-v2.draft');

    $this->postJson($route, $payload)->assertOk();
    $draft = ControlResponseDraft::sole();
    $responses = $draft->responses;
    $responses[0][0]['media'] = [[
        'disk' => 'local', 'path' => 'controls/'.$control->id.'/2026/11/evidence.jpg',
        'original_name' => 'evidence.jpg', 'mime' => 'image/jpeg', 'size' => 100,
    ]];
    $draft->forceFill(['responses' => $responses])->save();

    $payload['draft_id'] = $draft->id;
    $payload['expected_revision'] = 1;
    $payload['answers'][0][0]['selected'] = 'no';
    $this->postJson($route, $payload)->assertOk()->assertJsonPath('run.revision', 2);
    expect(data_get(ControlResponseDraft::sole()->responses, '0.0.media.0.original_name'))->toBe('evidence.jpg');

    $payload['draft_id'] = $draft->id;
    $payload['expected_revision'] = 2;
    $payload['answers'][0][0]['media'] = [['disk' => 'local', 'path' => 'controls/999/fake.jpg']];
    $this->postJson($route, $payload)->assertUnprocessable();
    expect(ControlResponseDraft::sole()->revision)->toBe(2);
});

it('rejects mismatched Focus V2 schemas and a second run while a draft is active', function (): void {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $route = route('page-checks.control.focus-v2.draft');

    $wrong = $payload;
    $wrong['schema_version'] = str_repeat('0', 64);
    $this->postJson($route, $wrong)
        ->assertStatus(409)
        ->assertJsonPath('error', 'schema_changed');

    $this->postJson($route, $payload)->assertOk();
    $another = $payload;
    $another['run_id'] = (string) Str::uuid();
    $this->postJson($route, $another)
        ->assertStatus(409)
        ->assertJsonPath('error', 'active_draft_exists');
    expect(ControlResponseDraft::count())->toBe(1);
});

it('authorizes Focus V2 saves only for the active supervisor who owns the draft', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $route = route('page-checks.control.focus-v2.draft');
    $this->postJson($route, $payload)->assertOk();

    $draft = ControlResponseDraft::sole();
    $payload['draft_id'] = $draft->id;
    $payload['expected_revision'] = 1;
    $payload['answers'][0][0]['selected'] = 'no';

    $this->actingAs($cleaner)->postJson($route, $payload)->assertForbidden();

    $other = User::create(['name' => 'Another supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)->postJson($route, $payload)
        ->assertStatus(409)
        ->assertJsonPath('error', 'draft_not_found');

    $supervisor->forceFill(['is_active' => false])->save();
    $this->actingAs($supervisor)->postJson($route, $payload)->assertForbidden();

    expect(ControlResponseDraft::sole()->revision)->toBe(1);
});

it('does not accept invalid Focus V2 answers or inactive staff', function (): void {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $route = route('page-checks.control.focus-v2.draft');
    $payload['answers'][0][0]['selected'] = 'not-an-option';

    $this->postJson($route, $payload)->assertUnprocessable();
    expect(ControlResponseDraft::count())->toBe(0);

    $payload['answers'][0][0]['selected'] = 'yes';
    $cleaner->forceFill(['is_active' => false])->save();
    $this->postJson($route, $payload)->assertUnprocessable();
    expect(ControlResponseDraft::count())->toBe(0);
});

function focusV2MediaFixture(): array
{
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    test()->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();

    return [$supervisor, $cleaner, $control, ControlResponseDraft::query()->sole(), $payload];
}

function focusV2SamplePng(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p6QAAAAASUVORK5CYII=', true);
}

function focusV2MediaStartPayload(Control $control, ControlResponseDraft $draft, string $binary): array
{
    return [
        'upload_id' => (string) Str::uuid(),
        'control_id' => $control->id,
        'draft_id' => $draft->id,
        'run_id' => $draft->run_id,
        'schema_version' => $draft->schema_version,
        'room_index' => 0,
        'question_index' => 0,
        'original_name' => 'evidence.png',
        'mime' => 'image/png',
        'size' => strlen($binary),
    ];
}

function focusV2PutChunk(string $uploadId, string $body, int $index = 0): \Illuminate\Testing\TestResponse
{
    return test()->call(
        'PUT',
        route('page-checks.control.focus-v2.media.chunk', [$uploadId, $index]),
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'],
        $body,
    );
}

it('stores inspection comment and searchable previous staff name in a real draft and result', function (): void {
    Queue::fake();
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $payload['setup']['comment'] = 'Общий комментарий к проверке: ключи были у консьержа.';
    $payload['setup']['previous_cleaner'] = 'Cleaner';

    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)
        ->assertOk()->assertJsonPath('run.revision', 1);
    $draft = ControlResponseDraft::query()->sole();
    expect($draft->comment)->toBe($payload['setup']['comment'])
        ->and($draft->previous_cleaner)->toBe('Cleaner');
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('setup.comment', $payload['setup']['comment'])
        ->assertJsonPath('setup.previous_cleaner', 'Cleaner');

    $this->postJson(route('page-checks.control.focus-v2.submit'), focusV2FinalPayload($draft))
        ->assertOk()->assertJsonPath('submitted', true);
    expect(ControlResponse::query()->sole()->comment)->toBe($payload['setup']['comment'])
        ->and(ControlResponse::query()->sole()->previous_cleaner)->toBe('Cleaner');
});

it('runs a genuine admin sandbox upload without creating responses, activity, rewards or Telegram notifications', function (): void {
    Queue::fake();
    Storage::fake('local');
    [$admin, $cleaner, $apartment, $control] = mountControlWorkflow();
    $admin->forceFill(['role' => 'admin'])->save();
    $this->actingAs($admin);

    $input = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $input['test_mode'] = true;
    $input['setup']['cleaner_id'] = '__test__';
    $input['setup']['previous_cleaner'] = 'Cleaner';
    $input['setup']['comment'] = 'Без статистики';

    $this->getJson(route('page-checks.control.focus-v2.bootstrap').'?test_mode=1')
        ->assertOk()->assertJsonPath('test_mode', true)
        ->assertJsonPath('setup.cleaner_id', '__test__')
        ->assertJsonPath('run.draft_id', null);
    $this->postJson(route('page-checks.control.focus-v2.draft'), $input)
        ->assertOk()->assertJsonPath('run.revision', 1);

    $sandbox = ControlResponseDraft::query()->sole();
    expect($sandbox->state)->toBe('sandbox')
        ->and($sandbox->cleaner_id)->toBeNull()
        ->and($sandbox->comment)->toBe('Без статистики');
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()->assertJsonPath('run.draft_id', null);
    $this->getJson(route('page-checks.control.focus-v2.bootstrap').'?test_mode=1')
        ->assertOk()->assertJsonPath('run.draft_id', $sandbox->id)
        ->assertJsonPath('setup.comment', 'Без статистики')
        ->assertJsonPath('setup.previous_cleaner', 'Cleaner');

    $binary = focusV2SamplePng();
    $upload = focusV2MediaStartPayload($control, $sandbox, $binary);
    $upload['test_mode'] = true;
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $upload)
        ->assertOk()->assertJsonPath('status', 'pending');

    $final = focusV2FinalPayload($sandbox);
    $final['test_mode'] = true;
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)
        ->assertUnprocessable()->assertJsonValidationErrors('media');

    focusV2PutChunk($upload['upload_id'], $binary)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $upload['upload_id']))
        ->assertOk()->assertJsonPath('status', 'ready');
    expect(FocusV2MediaUpload::query()->sole()->stored_path)
        ->toStartWith('focus-v2-sandbox/'.$admin->id.'/'.$sandbox->run_id.'/');
    $this->postJson(route('page-checks.control.focus-v2.media.attach', $upload['upload_id']), [
        'draft_id' => $sandbox->id, 'expected_revision' => $sandbox->revision,
    ])->assertOk()->assertJsonPath('run.revision', 2);
    $sandbox->refresh();

    $this->getJson(route('page-checks.control.focus-v2.bootstrap').'?test_mode=1')
        ->assertOk()
        ->assertJsonPath('media.0.0.0.upload_id', $upload['upload_id']);

    $fileUrl = route('page-checks.control.draft-media', [
        $control, 0, 0, 0, 'draft_id' => $sandbox->id, 'test_mode' => 1,
    ]);
    $this->get($fileUrl)->assertOk();
    $this->get(route('page-checks.control.draft-media', [
        $control, 0, 0, 0, 'draft_id' => $sandbox->id,
    ]))->assertNotFound();

    $final['expected_revision'] = $sandbox->revision;
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)
        ->assertOk()->assertJsonPath('submitted', true)
        ->assertJsonPath('test_mode', true)
        ->assertJsonPath('media.attached', 1)
        ->assertJsonPath('score_percent', 100)
        ->assertJsonMissingPath('response_id')
        ->assertJsonMissingPath('result_url');
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)
        ->assertOk()->assertJsonPath('replayed', true);
    expect($sandbox->fresh()->state)->toBe('sandbox_complete')
        ->and(ControlResponse::count())->toBe(0)
        ->and(ControlCompletionNotification::count())->toBe(0)
        ->and(DB::table('activity_log')->count())->toBe(0);
    Queue::assertNotPushed(SendControlCompletionNotification::class);

    $originalPath = FocusV2MediaUpload::query()->sole()->stored_path;
    DB::table('control_response_drafts')->where('id', $sandbox->id)
        ->update(['updated_at' => now()->subDays(8)]);
    $this->artisan('focus-v2:prune-sandbox --days=7')->assertExitCode(0);
    expect(ControlResponseDraft::count())->toBe(0)
        ->and(FocusV2MediaUpload::count())->toBe(0)
        ->and(ControlResponse::count())->toBe(0);
    Storage::disk('local')->assertMissing($originalPath);
});

it('blocks non-admins from injecting server sandbox saves or media into active production', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $input = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $input['test_mode'] = true;
    $input['setup']['cleaner_id'] = '__test__';
    $this->getJson(route('page-checks.control.focus-v2.bootstrap').'?test_mode=1')->assertForbidden();
    $this->postJson(route('page-checks.control.focus-v2.draft'), $input)->assertForbidden();
    $this->postJson(route('page-checks.control.focus-v2.submit'), [
        'test_mode' => true, ...focusV2FinalPayload(new ControlResponseDraft([
            'control_id' => $control->id, 'run_id' => $input['run_id'],
            'schema_version' => $input['schema_version'], 'revision' => 1,
        ])), 'draft_id' => 1,
    ])->assertForbidden();
    expect(ControlResponseDraft::count())->toBe(0)
        ->and(ControlResponse::count())->toBe(0);
});

it('benchmarks synthetic Focus media I/O without changing controls, uploads or files', function (): void {
    Storage::fake('local');
    $this->artisan('focus-v2:benchmark-media --mb=1 --chunk-kb=1024')->assertExitCode(0);
    $this->artisan('focus-v2:benchmark-media --mb=1 --chunk-kb=512')->assertExitCode(0);
    expect(Storage::disk('local')->allFiles('focus-v2-bench'))->toBe([])
        ->and(ControlResponse::count())->toBe(0)
        ->and(FocusV2MediaUpload::count())->toBe(0);
});

it('halves new video chunk requests without breaking previously started 512 KiB sessions', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $input = focusV2MediaStartPayload($control, $draft, focusV2SamplePng());
    $input['original_name'] = 'long-video.mp4';
    $input['mime'] = 'video/mp4';
    $input['size'] = 2 * 1024 * 1024 + 13;
    $route = route('page-checks.control.focus-v2.media.start');

    $this->postJson($route, $input)->assertOk()
        ->assertJsonPath('chunk_bytes', 1024 * 1024)
        ->assertJsonPath('total_chunks', 3);

    // Simulate a partial transfer registered by the previous deployment.
    // Replaying /start must keep its original chunk grid and upload UUID.
    $old = FocusV2MediaUpload::query()->sole();
    $old->chunk_bytes = 512 * 1024;
    $old->total_chunks = 5;
    $old->save();

    $this->postJson($route, $input)->assertOk()
        ->assertJsonPath('upload_id', $input['upload_id'])
        ->assertJsonPath('chunk_bytes', 512 * 1024)
        ->assertJsonPath('total_chunks', 5);

    expect(FocusV2MediaUpload::count())->toBe(1);
});

it('uploads Focus V2 evidence in chunks, resumes and attaches it exactly once', function (): void {
    Storage::fake('local');
    [, , $control, $draft, $payload] = focusV2MediaFixture();
    $file = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $file);
    $route = route('page-checks.control.focus-v2.media.start');

    $this->postJson($route, $init)
        ->assertOk()->assertJsonPath('status', 'pending')
        ->assertJsonPath('total_chunks', 1)->assertJsonPath('received', []);

    focusV2PutChunk($init['upload_id'], $file)->assertOk()->assertJsonPath('replayed', false);
    focusV2PutChunk($init['upload_id'], $file)->assertOk()->assertJsonPath('replayed', true);

    $this->postJson($route, $init)
        ->assertOk()->assertJsonPath('received.0', 0);
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))
        ->assertOk()->assertJsonPath('status', 'ready');
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))
        ->assertOk()->assertJsonPath('status', 'ready');

    $attach = route('page-checks.control.focus-v2.media.attach', $init['upload_id']);
    $this->postJson($attach, ['draft_id' => $draft->id, 'expected_revision' => 1])
        ->assertOk()->assertJsonPath('run.revision', 2)
        ->assertJsonPath('media_item.name', 'evidence.png');
    $this->postJson($attach, ['draft_id' => $draft->id, 'expected_revision' => 1])
        ->assertOk()->assertJsonPath('run.revision', 2);

    $saved = ControlResponseDraft::query()->sole();
    expect($saved->revision)->toBe(2)
        ->and($saved->responses[0][0]['media'])->toHaveCount(1)
        ->and($saved->responses[0][0]['media'][0]['upload_id'])->toBe($init['upload_id'])
        ->and(FocusV2MediaUpload::query()->sole()->status)->toBe('attached');

    $payload['draft_id'] = $draft->id;
    $payload['expected_revision'] = 2;
    $payload['answers'][0][0]['selected'] = 'no';
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)
        ->assertOk()->assertJsonPath('run.revision', 3);
    expect(ControlResponseDraft::query()->sole()->responses[0][0]['media'])->toHaveCount(1);
});

it('restores attached photo IDs after restart and lets only the owner delete unsubmitted media', function (): void {
    Storage::fake('local');
    [$supervisor, , $control, $draft] = focusV2MediaFixture();
    $file = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $file);
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();
    focusV2PutChunk($init['upload_id'], $file)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.attach', $init['upload_id']), [
        'draft_id' => $draft->id, 'expected_revision' => $draft->revision,
    ])->assertOk()->assertJsonPath('run.revision', 2);

    $saved = FocusV2MediaUpload::query()->sole();
    $path = $saved->stored_path;
    Storage::disk('local')->assertExists($path);
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('media.0.0.0.upload_id', $init['upload_id'])
        ->assertJsonCount(0, 'pending_uploads');

    $delete = route('page-checks.control.focus-v2.media.remove-attached', $init['upload_id']);
    $this->deleteJson($delete, ['expected_revision' => 1])->assertStatus(409);
    $other = User::create(['name' => 'Other supervisor', 'role' => 'supervisor',
        'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)->deleteJson($delete, ['expected_revision' => 2])->assertNotFound();
    $this->actingAs($supervisor);

    $this->deleteJson($delete, ['expected_revision' => 2])
        ->assertOk()->assertJsonPath('deleted', true)->assertJsonPath('run.revision', 3);
    expect(ControlResponseDraft::query()->sole()->responses[0][0]['media'])->toBe([])
        ->and(FocusV2MediaUpload::count())->toBe(0)
        ->and(ControlResponse::count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

it('enforces the 12 media limit for in-flight uploads and permits exact start replay', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $route = route('page-checks.control.focus-v2.media.start');
    $binary = focusV2SamplePng();
    $first = null;

    for ($index = 0; $index < 12; $index++) {
        $init = focusV2MediaStartPayload($control, $draft, $binary);
        $this->postJson($route, $init)->assertOk()->assertJsonPath('status', 'pending');
        $first ??= $init;
    }
    expect(FocusV2MediaUpload::query()->count())->toBe(12);
    // Replaying an existing upload must not consume another reservation.
    $this->postJson($route, $first)->assertOk()->assertJsonPath('upload_id', $first['upload_id']);

    $thirteenth = focusV2MediaStartPayload($control, $draft, $binary);
    $this->postJson($route, $thirteenth)->assertStatus(422);
    expect(FocusV2MediaUpload::query()->count())->toBe(12);

    // Cancellation releases a reservation for a new upload.
    $this->deleteJson(route('page-checks.control.focus-v2.media.cancel', $first['upload_id']))
        ->assertOk()->assertJsonPath('cancelled', true);
    $this->postJson($route, $thirteenth)->assertOk();
    expect(FocusV2MediaUpload::query()->whereIn('status', ['pending', 'ready'])->count())->toBe(12);
});

it('isolates Focus V2 uploads by supervisor and draft owner', function (): void {
    Storage::fake('local');
    [$supervisor, , $control, $draft] = focusV2MediaFixture();
    $init = focusV2MediaStartPayload($control, $draft, focusV2SamplePng());
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();

    $other = User::create(['name' => 'Other', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)
        ->getJson(route('page-checks.control.focus-v2.media.status', $init['upload_id']))
        ->assertNotFound();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))
        ->assertNotFound();

    $this->actingAs($supervisor);
    $changed = $init;
    $changed['room_index'] = 1;
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $changed)->assertStatus(422);
    $changed = $init;
    $changed['size']++;
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $changed)->assertStatus(409);
});

it('rejects corrupt chunks and cleans up cancelled Focus V2 uploads', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $binary = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $binary);
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();
    focusV2PutChunk($init['upload_id'], 'short')->assertStatus(422);
    focusV2PutChunk($init['upload_id'], $binary)->assertOk();
    focusV2PutChunk($init['upload_id'], str_repeat('X', strlen($binary)))->assertStatus(409);
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))
        ->assertOk()->assertJsonPath('status', 'ready');

    $path = FocusV2MediaUpload::query()->sole()->stored_path;
    Storage::disk('local')->assertExists($path);
    $this->deleteJson(route('page-checks.control.focus-v2.media.cancel', $init['upload_id']))
        ->assertOk()->assertJsonPath('cancelled', true);
    Storage::disk('local')->assertMissing($path);
    expect(FocusV2MediaUpload::query()->sole()->status)->toBe('cancelled');
});

it('rejects too large media and refuses to attach a stale Focus V2 revision', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $file = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $file);
    $huge = $init;
    $huge['size'] = 101 * 1024 * 1024;
    $huge['mime'] = 'video/mp4';
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $huge)->assertUnprocessable();

    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();
    focusV2PutChunk($init['upload_id'], $file)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.attach', $init['upload_id']), [
        'draft_id' => $draft->id, 'expected_revision' => 0,
    ])->assertStatus(409);
    expect(ControlResponseDraft::query()->sole()->revision)->toBe(1)
        ->and(FocusV2MediaUpload::query()->sole()->status)->toBe('ready');
});

it('resumes a two-chunk Focus V2 transfer after the final part arrives first', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $chunkBytes = 1024 * 1024;
    $binary = focusV2SamplePng().str_repeat(' ', $chunkBytes);
    $init = focusV2MediaStartPayload($control, $draft, $binary);

    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)
        ->assertOk()->assertJsonPath('total_chunks', 2)
        ->assertJsonPath('chunk_bytes', $chunkBytes);

    focusV2PutChunk($init['upload_id'], substr($binary, $chunkBytes), 1)->assertOk();
    $this->getJson(route('page-checks.control.focus-v2.media.status', $init['upload_id']))
        ->assertOk()->assertJsonPath('received.0', 1);
    focusV2PutChunk($init['upload_id'], substr($binary, 0, $chunkBytes), 0)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))
        ->assertOk()->assertJsonPath('status', 'ready');

    $upload = FocusV2MediaUpload::query()->sole();
    expect(Storage::disk('local')->size($upload->stored_path))->toBe(strlen($binary));
});

it('prunes abandoned Focus V2 files but never removes attached evidence', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $binary = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $binary);
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();
    focusV2PutChunk($init['upload_id'], $binary)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))->assertOk();

    $upload = FocusV2MediaUpload::query()->sole();
    $path = $upload->stored_path;
    $upload->forceFill(['updated_at' => now()->subDays(3)])->save();
    $this->artisan('focus-v2:prune-media')->assertExitCode(0);

    expect(FocusV2MediaUpload::query()->count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

it('only prunes explicitly discarded production uploads after opt-in', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $binary = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $binary);
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();
    focusV2PutChunk($init['upload_id'], $binary)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))->assertOk();

    $upload = FocusV2MediaUpload::query()->sole();
    $path = $upload->stored_path;
    $upload->forceFill(['updated_at' => now()->subDays(3)])->save();

    $environment = app()->environment();
    try {
        app()->detectEnvironment(fn (): string => 'production');
        config()->set('focus-v2.production_media_prune', true);
        $this->artisan('focus-v2:prune-media')->assertExitCode(0);
        expect(FocusV2MediaUpload::query()->count())->toBe(1);
        Storage::disk('local')->assertExists($path);

        $draft->forceFill(['state' => 'discarded'])->save();
        config()->set('focus-v2.production_media_prune', false);
        $this->artisan('focus-v2:prune-media')->assertExitCode(0);
        expect(FocusV2MediaUpload::query()->count())->toBe(1);
        Storage::disk('local')->assertExists($path);

        config()->set('focus-v2.production_media_prune', true);
        $this->artisan('focus-v2:prune-media')->assertExitCode(0);
        expect(FocusV2MediaUpload::query()->count())->toBe(0);
        Storage::disk('local')->assertMissing($path);
    } finally {
        app()->detectEnvironment(fn (): string => $environment);
        config()->set('focus-v2.production_media_prune', false);
    }
});

it('preserves attached Focus V2 evidence when a completed draft is deleted', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $file = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $file);

    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();
    focusV2PutChunk($init['upload_id'], $file)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.attach', $init['upload_id']), [
        'draft_id' => $draft->id,
        'expected_revision' => $draft->revision,
    ])->assertOk();

    $upload = FocusV2MediaUpload::query()->sole();
    $path = $upload->stored_path;
    $draft->delete(); // The normal Focus submit removes the active draft.
    $upload->forceFill(['updated_at' => now()->subDays(3)])->save();

    $this->artisan('focus-v2:prune-media')->assertExitCode(0);

    expect(FocusV2MediaUpload::query()->count())->toBe(0);
    Storage::disk('local')->assertExists($path);
});

function focusV2FinalPayload(ControlResponseDraft $draft): array
{
    return [
        'control_id' => $draft->control_id,
        'run_id' => $draft->run_id,
        'schema_version' => $draft->schema_version,
        'draft_id' => $draft->id,
        'expected_revision' => $draft->revision,
    ];
}

it('finishes Focus V2 from the stored draft with canonical scores and one notification', function (): void {
    Queue::fake();
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $cleaner->forceFill(['telegram_id' => 'focus-v2-test-chat'])->save();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();
    $draft = ControlResponseDraft::query()->sole();
    $final = focusV2FinalPayload($draft);
    $route = route('page-checks.control.focus-v2.submit');

    $this->postJson($route, $final)
        ->assertOk()
        ->assertJsonPath('submitted', true)
        ->assertJsonPath('replayed', false)
        ->assertJsonPath('score_percent', 100)
        ->assertJsonPath('total_points', 1)
        ->assertJsonPath('max_points', 1)
        ->assertJsonPath('result_zone', 'green');

    $result = ControlResponse::query()->sole();
    expect($result->supervisor_id)->toBe($supervisor->id)
        ->and($result->submission_token)->toBe($payload['run_id'])
        ->and($result->schema_version)->toBe($payload['schema_version'])
        ->and($result->responses)->toBe($draft->responses)
        ->and(ControlResponseDraft::count())->toBe(0)
        ->and(ControlCompletionNotification::count())->toBe(1)
        ->and(DB::table('activity_log')->where('event', 'control_completed')->count())->toBe(1);

    $this->postJson($route, $final)
        ->assertOk()
        ->assertJsonPath('submitted', true)
        ->assertJsonPath('replayed', true)
        ->assertJsonPath('response_id', $result->id)
        ->assertJsonPath('result_url', route('page-profile.checks.result', $result));

    expect(ControlResponse::count())->toBe(1)
        ->and(ControlCompletionNotification::count())->toBe(1)
        ->and(DB::table('activity_log')->where('event', 'control_completed')->count())->toBe(1);
    Queue::assertPushed(SendControlCompletionNotification::class, 1);
});

it('refuses to finish incomplete Focus V2 controls without deleting the draft', function (): void {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $payload['answers'][0][0]['selected'] = '';
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();
    $draft = ControlResponseDraft::query()->sole();

    $this->postJson(route('page-checks.control.focus-v2.submit'), focusV2FinalPayload($draft))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('answers.0.0');
    expect(ControlResponseDraft::count())->toBe(1)
        ->and(ControlResponse::count())->toBe(0);
});

it('requires the latest revision and the draft owner to finalize Focus V2', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();
    $draft = ControlResponseDraft::query()->sole();
    $route = route('page-checks.control.focus-v2.submit');
    $input = focusV2FinalPayload($draft);

    $changed = $input;
    $changed['expected_revision'] = 999;
    $this->postJson($route, $changed)->assertStatus(409);

    $changed = $input;
    $changed['schema_version'] = str_repeat('0', 64);
    $this->postJson($route, $changed)->assertStatus(409);

    $other = User::create(['name' => 'Other supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)->postJson($route, $input)->assertStatus(409);
    $this->actingAs($cleaner)->postJson($route, $input)->assertForbidden();
    $this->actingAs($supervisor);

    expect(ControlResponse::count())->toBe(0)
        ->and(ControlResponseDraft::count())->toBe(1);
});

it('refuses Focus V2 completion until photo chunks are assembled and attached', function (): void {
    Queue::fake();
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $file = focusV2SamplePng();
    $init = focusV2MediaStartPayload($control, $draft, $file);
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();

    $submit = route('page-checks.control.focus-v2.submit');
    $this->postJson($submit, focusV2FinalPayload($draft))
        ->assertUnprocessable()->assertJsonValidationErrors('media');
    expect(ControlResponse::count())->toBe(0)
        ->and(ControlResponseDraft::count())->toBe(1)
        ->and(ControlCompletionNotification::count())->toBe(0);

    focusV2PutChunk($init['upload_id'], $file)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.media.complete', $init['upload_id']))
        ->assertOk()->assertJsonPath('status', 'ready');

    $this->postJson($submit, focusV2FinalPayload($draft))
        ->assertUnprocessable()->assertJsonValidationErrors('media');

    $this->postJson(route('page-checks.control.focus-v2.media.attach', $init['upload_id']), [
        'draft_id' => $draft->id, 'expected_revision' => $draft->revision,
    ])->assertOk();

    $draft->refresh();
    $this->postJson($submit, focusV2FinalPayload($draft))
        ->assertOk()->assertJsonPath('submitted', true)
        ->assertJsonPath('media.state', 'complete')
        ->assertJsonPath('media.attached', 1);

    expect(ControlResponse::count())->toBe(1)
        ->and(ControlResponseDraft::count())->toBe(0)
        ->and(ControlCompletionNotification::count())->toBe(1)
        ->and(FocusV2MediaUpload::query()->sole()->status)->toBe('attached');
});

it('lets users cancel a failed draft video without leaving an incomplete final result', function (): void {
    Queue::fake();
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $init = focusV2MediaStartPayload($control, $draft, focusV2SamplePng());
    $init['original_name'] = 'proof.mp4';
    $init['mime'] = 'video/mp4';
    $init['size'] = 6 * 1024 * 1024;

    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)
        ->assertOk()->assertJsonPath('status', 'pending');
    $this->deleteJson(route('page-checks.control.focus-v2.media.cancel', $init['upload_id']))
        ->assertOk()->assertJsonPath('cancelled', true);

    $this->postJson(route('page-checks.control.focus-v2.submit'), focusV2FinalPayload($draft))
        ->assertOk()->assertJsonPath('media.state', 'complete')
        ->assertJsonPath('media.total', 0);

    expect(FocusV2MediaUpload::count())->toBe(0)
        ->and(ControlResponse::count())->toBe(1)
        ->and(ControlCompletionNotification::count())->toBe(1);
});

it('returns only the current supervisor pending-upload manifest for safe draft resume', function (): void {
    Storage::fake('local');
    [$supervisor, $cleaner, $control, $draft] = focusV2MediaFixture();
    $init = focusV2MediaStartPayload($control, $draft, focusV2SamplePng());
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $init)->assertOk();

    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()
        ->assertJsonPath('pending_uploads.0.upload_id', $init['upload_id'])
        ->assertJsonPath('pending_uploads.0.status', 'pending')
        ->assertJsonMissingPath('pending_uploads.0.stored_path');

    $other = User::create(['name' => 'Other supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)
        ->getJson(route('page-checks.control.focus-v2.media.status', $init['upload_id']))
        ->assertNotFound();

    $this->actingAs($cleaner)
        ->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertForbidden();
    $this->actingAs($supervisor)
        ->getJson(route('page-checks.control.focus-v2.media.status', $init['upload_id']))
        ->assertOk();
});

it('rejects missing files in Focus V2 without creating a completed result', function (): void {
    Storage::fake('local');
    [, , $control, $draft] = focusV2MediaFixture();
    $responses = $draft->responses;
    $responses[0][0]['media'] = [[
        'disk' => 'local', 'path' => 'controls/'.$control->id.'/2026/11/missing.png',
        'original_name' => 'missing.png', 'mime' => 'image/png', 'size' => 120,
    ]];
    $draft->forceFill(['responses' => $responses])->save();
    $this->postJson(route('page-checks.control.focus-v2.submit'), focusV2FinalPayload($draft))
        ->assertUnprocessable()->assertJsonValidationErrors('answers.0.0');
    expect(ControlResponse::count())->toBe(0)
        ->and(ControlResponseDraft::count())->toBe(1);
});

it('queues one durable completion notification for each Classic and Focus result', function (): void {
    Queue::fake();
    [$supervisor, $cleaner, $apartment] = mountControlWorkflow();
    $cleaner->forceFill(['telegram_id' => 'test-recipient-chat'])->save();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'yes')
        ->call('start')
        ->call('review')
        ->call('submit')
        ->assertSet('submitted', true);

    $notifications = DB::table('control_completion_notifications')->orderBy('control_response_id')->get();

    foreach ($notifications as $notification) {
        app(ControlCompletionNotificationService::class)->queueFor(
            ControlResponse::query()->findOrFail($notification->control_response_id),
        );
    }

    expect($notifications)->toHaveCount(2)
        ->and($notifications->pluck('recipient_user_id')->unique()->all())->toBe([$cleaner->id])
        ->and($notifications->pluck('status')->unique()->all())->toBe(['pending']);

    Queue::assertPushed(SendControlCompletionNotification::class, 2);
    foreach ($notifications as $notification) {
        Queue::assertPushed(
            SendControlCompletionNotification::class,
            fn (SendControlCompletionNotification $job): bool => $job->notificationId === $notification->id,
        );
    }
});

it('sends a single Work Bot result message with a Mini App deep link', function (): void {
    config([
        'services.telegram.bot_token' => 'test-bot-token',
        'services.telegram.bot_username' => 'tris_test_bot',
    ]);
    Http::preventStrayRequests();
    Http::fake(['https://api.telegram.org/*' => Http::response([
        'ok' => true,
        'result' => ['message_id' => 77],
    ])]);

    [$response, $notification, $cleaner] = createControlCompletionNotificationFixture();
    $job = new SendControlCompletionNotification((int) $notification->id);

    $job->handle(app(TelegramBotService::class), app(TelegramOutboundMonitor::class), app(ControlCompletionNotificationService::class));
    $job->handle(app(TelegramBotService::class), app(TelegramOutboundMonitor::class), app(ControlCompletionNotificationService::class));

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.telegram.org/bottest-bot-token/sendMessage'
        && data_get($request->data(), 'chat_id') === 'test-recipient-chat'
        && str_contains((string) data_get($request->data(), 'text'), 'Apartment')
        && str_contains((string) data_get($request->data(), 'text'), '🟢 <b>Контроль качества завершён</b>')
        && str_contains((string) data_get($request->data(), 'text'), 'Ошибки:')
        && data_get($request->data(), 'reply_markup.inline_keyboard.0.0.url')
            === 'https://t.me/tris_test_bot?startapp=control_result_'.$response->id,
    );

    expect($notification->fresh()->status)->toBe('sent')
        ->and($notification->fresh()->telegram_message_id)->toBe(77)
        ->and($cleaner->fresh()->telegram_id)->toBe('test-recipient-chat')
        ->and(ControlResponse::query()->whereKey($response->id)->exists())->toBeTrue();
});

it('keeps a completed Classic result when the Work Bot returns an error', function (): void {
    config([
        'services.telegram.bot_token' => 'test-bot-token',
        'services.telegram.bot_username' => 'tris_test_bot',
    ]);
    Http::preventStrayRequests();
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 502)]);

    [, $cleaner, $apartment] = mountControlWorkflow();
    $cleaner->forceFill(['telegram_id' => 'test-recipient-chat'])->save();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    expect(ControlResponse::query()->count())->toBe(1)
        ->and(ControlCompletionNotification::query()->sole()->status)->toBe('uncertain');
    Http::assertSentCount(1);
});

it('retries a definite Telegram rate limit without duplicating a completed send', function (): void {
    config([
        'services.telegram.bot_token' => 'test-bot-token',
        'services.telegram.bot_username' => 'tris_test_bot',
    ]);
    Http::preventStrayRequests();
    Http::fakeSequence()
        ->push(['ok' => false, 'parameters' => ['retry_after' => 10]], 429)
        ->push(['ok' => true, 'result' => ['message_id' => 78]], 200);

    [, $notification] = createControlCompletionNotificationFixture();
    $job = new SendControlCompletionNotification((int) $notification->id);
    $telegram = app(TelegramBotService::class);
    $monitor = app(TelegramOutboundMonitor::class);
    $links = app(ControlCompletionNotificationService::class);

    $job->handle($telegram, $monitor, $links);
    expect($notification->fresh()->status)->toBe('pending')
        ->and($notification->fresh()->attempts)->toBe(1)
        ->and($notification->fresh()->next_attempt_at)->not->toBeNull();

    $this->travel(11)->seconds();
    $job->handle($telegram, $monitor, $links);
    $job->handle($telegram, $monitor, $links);

    Http::assertSentCount(2);
    expect($notification->fresh()->status)->toBe('sent')
        ->and($notification->fresh()->attempts)->toBe(2)
        ->and($notification->fresh()->telegram_message_id)->toBe(78);
});

it('marks an ambiguous Telegram timeout uncertain and does not send it again', function (): void {
    config([
        'services.telegram.bot_token' => 'test-bot-token',
        'services.telegram.bot_username' => 'tris_test_bot',
    ]);
    Http::preventStrayRequests();
    $requestAttempts = 0;
    Http::fake(function () use (&$requestAttempts) {
        $requestAttempts++;
        throw new ConnectionException('simulated timeout');
    });

    [$response, $notification] = createControlCompletionNotificationFixture();
    $job = new SendControlCompletionNotification((int) $notification->id);
    $telegram = app(TelegramBotService::class);
    $monitor = app(TelegramOutboundMonitor::class);
    $links = app(ControlCompletionNotificationService::class);

    $job->handle($telegram, $monitor, $links);
    $job->handle($telegram, $monitor, $links);

    expect($notification->fresh()->status)->toBe('uncertain')
        ->and($notification->fresh()->attempts)->toBe(1)
        ->and($requestAttempts)->toBe(1)
        ->and(ControlResponse::query()->whereKey($response->id)->exists())->toBeTrue();
});

it('redispatches stale pending notifications from the outbox scanner', function (): void {
    Queue::fake();
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $response = ControlResponse::create([
        'control_id' => $control->id,
        'supervisor_id' => auth()->id(),
        'cleaner_id' => $cleaner->id,
        'apartment_id' => $apartment,
        'inspection_date' => now()->toDateString(),
        'responses' => [],
        'schema_snapshot' => $control->main,
        'status' => ControlResponse::STATUS_SENT,
        'sent_at' => now(),
    ]);
    ControlCompletionNotification::create([
        'control_response_id' => $response->id,
        'recipient_user_id' => $cleaner->id,
        'status' => 'pending',
        'last_dispatched_at' => now()->subMinutes(6),
    ]);

    $this->artisan('controls:dispatch-completion-notifications')->assertSuccessful();

    Queue::assertPushed(SendControlCompletionNotification::class, 1);
});

it('opens only the completed result authorized for the signed Mini App user', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $token = 'test-mini-app-token';
    config(['services.telegram.bot_token' => $token]);
    $cleaner->forceFill(['telegram_id' => '701'])->save();
    $response = ControlResponse::create([
        'control_id' => $control->id,
        'supervisor_id' => $supervisor->id,
        'cleaner_id' => $cleaner->id,
        'apartment_id' => $apartment,
        'inspection_date' => now()->toDateString(),
        'responses' => [],
        'schema_snapshot' => $control->main,
        'status' => ControlResponse::STATUS_SENT,
        'sent_at' => now(),
    ]);

    $this->postJson(route('telegram.auth'), [
        'init_data' => signedControlResultStartData('701', 'control_result_'.$response->id, $token),
    ])
        ->assertOk()
        ->assertJsonPath('redirect', route('page-profile.checks.result', $response));

    $other = User::create([
        'name' => 'Other cleaner',
        'role' => 'cleaner',
        'status' => 'approved',
        'is_active' => true,
        'telegram_id' => '702',
    ]);

    $this->postJson(route('telegram.auth'), [
        'init_data' => signedControlResultStartData((string) $other->telegram_id, 'control_result_'.$response->id, $token),
    ])->assertForbidden();
});

it('rejects expired and future Telegram Mini App initData timestamps', function (): void {
    $token = 'test-mini-app-token';
    config(['services.telegram.bot_token' => $token]);
    $service = app(TelegramMiniAppService::class);

    expect(fn () => $service->validate(signedControlResultStartData('701', '', $token, now()->timestamp - 86401)))
        ->toThrow(HttpException::class);

    expect(fn () => $service->validate(signedControlResultStartData('701', '', $token, now()->timestamp + 120)))
        ->toThrow(HttpException::class);

    $signed = signedControlResultStartData('701', 'control_result_1', $token);
    $tampered = str_replace('control_result_1', 'control_result_2', $signed);
    expect(fn () => $service->validate($tampered))
        ->toThrow(HttpException::class);
});

it('hides corrective details and does not require them for a negative answer', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'no')
        ->call('openReview')
        ->assertHasNoErrors()
        ->assertSet('reviewSheetOpen', true)
        ->assertDontSee('Уточнить исправление')
        ->assertDontSee('Что исправить')
        ->assertSee('Ответ: Нет')
        ->call('confirmSubmit')
        ->assertHasNoErrors()
        ->assertSet('reviewSheetOpen', false)
        ->assertRedirect();
});

it('does not acknowledge an empty Classic upload as saved', function () {
    mountControlWorkflow();

    Livewire::test('forms.page-control')
        ->call('finishPhotoUpload', 0, 0)
        ->assertReturned('Файл не получен сервером. Повторите загрузку.');

    expect(DB::table('control_response_drafts')->count())->toBe(0);
});

it('does not acknowledge a malformed Classic temporary file as saved', function () {
    mountControlWorkflow();
    Livewire::test('forms.page-control')->set('photoUploads.0.0', ['missing-file'])
        ->call('finishPhotoUpload', 0, 0)->assertReturned('Файл не получен сервером. Повторите загрузку.');
    expect(ControlResponseDraft::query()->count())->toBe(0);
});

it('cleans a failed Classic media write and safely retries without duplicate physical files', function () {
    mountControlWorkflow();
    Storage::fake('local');
    $id = (string) Str::uuid();
    $component = Livewire::test('forms.page-control')->call('setAnswer', 0, 0, 'no');
    ControlResponseDraft::saving(fn () => throw new RuntimeException('Simulated draft write failure'));
    try {
        $component->set('photoUploads.0.0.'.$id.'_1', UploadedFile::fake()->image('proof.jpg'))
            ->call('finishPhotoUpload', 0, 0, $id, $id.'_1')
            ->assertReturned('Не удалось сохранить файл. Повторите загрузку.');
    } finally {
        ControlResponseDraft::flushEventListeners();
    }
    expect(Storage::disk('local')->allFiles('control-drafts'))->toBe([]);
    $component->assertSet('answers.0.0.selected', 'no')
        ->set('photoUploads.0.0.'.$id.'_2', UploadedFile::fake()->image('proof.jpg'))
        ->call('finishPhotoUpload', 0, 0, $id, $id.'_2')->assertReturned('saved');
    expect(ControlResponseDraft::query()->sole()->responses[0][0]['media'])->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles('control-drafts'))->toHaveCount(1);
});

it('does not duplicate a Classic attachment when its save acknowledgement is retried', function () {
    mountControlWorkflow();
    Storage::fake('local');
    $uploadId = (string) Str::uuid();

    Livewire::test('forms.page-control')
        ->set('photoUploads.0.0.'.$uploadId.'_1', UploadedFile::fake()->image('one.jpg'))
        ->call('finishPhotoUpload', 0, 0, $uploadId, $uploadId.'_1')
        ->set('photoUploads.0.0.'.$uploadId.'_2', UploadedFile::fake()->image('one.jpg'))
        ->call('finishPhotoUpload', 0, 0, $uploadId, $uploadId.'_2');

    $media = json_decode(DB::table('control_response_drafts')->value('responses'), true)[0][0]['media'];
    expect($media)->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles('control-drafts'))->toHaveCount(1);
});

it('retains five Classic photos in the same draft across save acknowledgements and autosave', function () {
    mountControlWorkflow();
    Storage::fake('local');
    $component = Livewire::test('forms.page-control');
    $uploadIds = [];

    for ($i = 1; $i <= 5; $i++) {
        $uploadId = (string) Str::uuid();
        $uploadIds[] = $uploadId;
        $component->set('photoUploads.0.0.'.$uploadId.'_1', UploadedFile::fake()->image('photo'.$i.'.jpg'))
            ->call('finishPhotoUpload', 0, 0, $uploadId, $uploadId.'_1')
            ->assertReturned('saved');
    }

    $component->call('saveDraftAuto');
    $media = json_decode(DB::table('control_response_drafts')->sole()->responses, true)[0][0]['media'];
    expect($media)->toHaveCount(5)
        ->and(array_column($media, 'upload_id'))->toBe($uploadIds)
        ->and(Storage::disk('local')->allFiles('control-drafts'))->toHaveCount(5);
    foreach ($media as $item) {
        Storage::disk('local')->assertExists($item['path']);
    }
    Livewire::test('forms.page-control')->assertSet('answers.0.0.media', $media);
});

it('serializes Classic autosave with a media acknowledgement instead of overwriting its file', function () {
    mountControlWorkflow();
    Storage::fake('local');
    $autosave = Livewire::test('forms.page-control')->set('comment', 'Initial')->call('saveDraftAuto');
    $id = (string) Str::uuid();
    $uploader = Livewire::test('forms.page-control')
        ->set('photoUploads.0.0.'.$id.'_1', UploadedFile::fake()->image('proof.jpg'));
    $interleaved = false;
    $acknowledgement = null;

    ControlResponseDraft::updating(function () use ($uploader, $id, &$interleaved, &$acknowledgement): void {
        if (! $interleaved) {
            $interleaved = true;
            $acknowledgement = $uploader->instance()->finishPhotoUpload(0, 0, $id, $id.'_1');
        }
    });
    try {
        $autosave->set('comment', 'Changed during upload')
            ->set('answers.0.0.custom', 'Answer changed during upload')
            ->call('saveDraftAuto');
    } finally {
        ControlResponseDraft::flushEventListeners();
    }

    if ($acknowledgement !== 'saved') {
        $uploader->call('finishPhotoUpload', 0, 0, $id, $id.'_1')->assertReturned('saved');
    }
    $media = ControlResponseDraft::query()->sole()->responses[0][0]['media'];
    expect($interleaved)->toBeTrue()
        ->and($media)->toHaveCount(1)
        ->and($media[0]['upload_id'])->toBe($id)
        ->and(Storage::disk('local')->size($media[0]['path']))->toBeGreaterThan(0)
        ->and(Storage::disk('local')->allFiles('control-drafts'))->toHaveCount(1)
        ->and($acknowledgement)->toBe('Сохранение ещё выполняется. Повторите попытку.');
    Livewire::test('forms.page-control')->assertSet('answers.0.0.media', $media);
});

it('serializes Classic removal and removes the identified attachment despite shifted indexes', function () {
    [$supervisor, , , $control] = mountControlWorkflow();
    Storage::fake('local');
    $component = Livewire::test('forms.page-control');
    $ids = [];
    foreach (range(1, 3) as $number) {
        $id = $ids[] = (string) Str::uuid();
        $component->set('photoUploads.0.0.'.$id.'_1', UploadedFile::fake()->image('proof'.$number.'.jpg'))
            ->call('finishPhotoUpload', 0, 0, $id, $id.'_1');
    }
    $lock = Cache::lock('control-draft-media:'.$control->id.':'.$supervisor->id, 30);
    $lock->get();
    try {
        $component->call('removeQueuedPhoto', 0, 0, 0, $ids[0]);
        expect(ControlResponseDraft::query()->sole()->responses[0][0]['media'])->toHaveCount(3);
    } finally {
        $lock->release();
    }
    $component->call('removeQueuedPhoto', 0, 0, 0, $ids[0])
        ->call('removeQueuedPhoto', 0, 0, 1, $ids[1]);
    $media = ControlResponseDraft::query()->sole()->responses[0][0]['media'];
    expect(array_column($media, 'upload_id'))->toBe([$ids[2]])
        ->and(Storage::disk('local')->allFiles('control-drafts'))->toHaveCount(1);
});

it('retains all twelve Classic attachments and rejects a thirteenth without deleting prior files', function () {
    mountControlWorkflow();
    Storage::fake('local');
    $component = Livewire::test('forms.page-control');
    foreach (range(1, 12) as $number) {
        $id = (string) Str::uuid();
        $component->set('photoUploads.0.0.'.$id.'_1', UploadedFile::fake()->image('proof'.$number.'.jpg'))
            ->call('finishPhotoUpload', 0, 0, $id, $id.'_1')->assertReturned('saved');
    }
    $id = (string) Str::uuid();
    $component->set('photoUploads.0.0.'.$id.'_1', UploadedFile::fake()->image('extra.jpg'))
        ->call('finishPhotoUpload', 0, 0, $id, $id.'_1')->assertReturned('Максимум 12 файлов на один вопрос');
    $media = ControlResponseDraft::query()->sole()->responses[0][0]['media'];
    expect($media)->toHaveCount(12)
        ->and(array_unique(array_column($media, 'upload_id')))->toHaveCount(12)
        ->and(Storage::disk('local')->allFiles('control-drafts'))->toHaveCount(12);
    foreach ($media as $file) {
        expect(Storage::disk('local')->size($file['path']))->toBe($file['size']);
    }
});

it('preserves real Classic video bytes through reload, finalization, Range and authorized download', function (string $extension, string $mime) {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    Storage::fake('local');
    $path = base_path('tests/Fixtures/ControlMedia/green.'.$extension);
    $id = (string) Str::uuid();
    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)->set('apartment_id', $apartment)
        ->set('photoUploads.0.0.'.$id.'_1', UploadedFile::fake()->createWithContent('clip.'.$extension, file_get_contents($path))
            ->mimeType((new finfo(FILEINFO_MIME_TYPE))->file($path)))
        ->call('finishPhotoUpload', 0, 0, $id, $id.'_1')->assertReturned('saved');
    $media = ControlResponseDraft::query()->sole()->responses[0][0]['media'];
    expect($media[0]['mime'])->toBe($mime)
        ->and(hash('sha256', Storage::disk('local')->get($media[0]['path'])))->toBe(hash_file('sha256', $path));
    $draftUrl = route('page-checks.control.draft-media', [$control, 0, 0, 0]);
    $this->get($draftUrl, ['Range' => 'bytes=0-31'])->assertStatus(206)->assertHeader('Content-Length', '32')->assertHeader('Content-Type', $mime);
    $this->get($draftUrl.'?download=1')->assertDownload('clip.'.$extension);
    $other = User::create(['name' => 'Other supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)->get($draftUrl)->assertNotFound();
    Livewire::test('forms.page-control')->call('removeQueuedPhoto', 0, 0, 0);
    Storage::disk('local')->assertExists($media[0]['path']);
    $this->actingAs($supervisor);
    Livewire::test('forms.page-control')->assertSet('answers.0.0.media', $media)
        ->call('setAnswer', 0, 0, 'yes')->call('confirmSubmit')->assertRedirect();
    $result = ControlResponse::query()->sole();
    $saved = $result->responses[0][0]['media'];
    expect($saved)->toHaveCount(1)
        ->and(hash('sha256', Storage::disk('local')->get($saved[0]['path'])))->toBe(hash_file('sha256', $path));
    Storage::disk('local')->assertMissing($media[0]['path']);
    $url = route('page-checks.control.result-media', [$result, 0, 0, 0]);
    $this->get($url, ['Range' => 'bytes=0-31'])->assertStatus(206)->assertHeader('Content-Type', $mime);
    $this->actingAs($other)->get($url)->assertOk();
    $this->actingAs($cleaner)->get($url.'?download=1')->assertDownload('clip.'.$extension);
})->with([['mp4', 'video/mp4'], ['mov', 'video/quicktime'], ['webm', 'video/webm']]);

it('keeps committed Classic media when the completed cache marker fails', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');
    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('proof.jpg')])
        ->call('finishPhotoUpload', 0, 0);

    Cache::extend('control-marker-failure', fn () => Cache::repository(new class extends ArrayStore
    {
        public function put($key, $value, $seconds)
        {
            if (str_ends_with($key, ':completed')) {
                throw new RuntimeException('Synthetic cache write failure');
            }

            return parent::put($key, $value, $seconds);
        }
    })
    );
    config(['cache.default' => 'control-marker-failure', 'cache.stores.control-marker-failure' => ['driver' => 'control-marker-failure']]);

    $staleComponent = Livewire::test('forms.page-control');
    $component->call('submit')->assertRedirect();
    $response = ControlResponse::query()->sole();
    expect($response->status)->toBe(ControlResponse::STATUS_SENT);
    Storage::disk('local')->assertExists($response->responses[0][0]['media'][0]['path']);
    $staleComponent->call('submit');
    expect(ControlResponse::query()->count())->toBe(1);
});

it('does not acknowledge a late Classic attachment between result creation and draft cleanup', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');
    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('saved.jpg')])
        ->call('finishPhotoUpload', 0, 0);
    $id = (string) Str::uuid();
    $lateUpload = Livewire::test('forms.page-control')
        ->set('photoUploads.0.0.'.$id.'_1', UploadedFile::fake()->image('late.jpg'));
    $ack = null;
    ControlResponse::created(function () use ($lateUpload, $id, &$ack): void {
        $ack = $lateUpload->instance()->finishPhotoUpload(0, 0, $id, $id.'_1');
    });
    try {
        $component->call('confirmSubmit')->assertRedirect();
    } finally {
        ControlResponse::flushEventListeners();
    }
    expect($ack)->toBe('Сохранение ещё выполняется. Повторите попытку.')
        ->and(ControlResponseDraft::query()->count())->toBe(0)
        ->and(ControlResponse::query()->sole()->responses[0][0]['media'])->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles('controls'))->toHaveCount(1);
});

it('stores actual PNG and WebP bytes without changing existing Classic answers', function (string $extension, string $mime) {
    mountControlWorkflow();
    Storage::fake('local');
    $image = UploadedFile::fake()->image('proof.'.$extension, 40, 30);
    $bytes = file_get_contents($image->getPathname());
    expect((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes))->toBe($mime);
    Livewire::test('forms.page-control')->call('setAnswer', 0, 0, 'no')
        ->set('photoUploads.0.0', [$image])->call('finishPhotoUpload', 0, 0)->assertReturned('saved');
    $draft = ControlResponseDraft::query()->sole()->responses[0][0];
    expect($draft['selected'])->toBe('no')
        ->and(hash('sha256', Storage::disk('local')->get($draft['media'][0]['path'])))->toBe(hash('sha256', $bytes));
    Livewire::test('forms.page-control')->assertSet('answers.0.0.selected', 'no')->assertCount('answers.0.0.media', 1);
})->with([['png', 'image/png'], ['webp', 'image/webp']]);

it('preserves legacy loader preview navigation without showing the removed overlay', function () {
    [$supervisor] = mountControlWorkflow();

    auth()->logout();

    $this->get('/?loader_preview=1')
        ->assertRedirect(route('landing.page', ['loader_preview' => '1']));

    $this->actingAs($supervisor)
        ->get('/?loader_preview=1')
        ->assertRedirect(route('page-home', ['loader_preview' => '1']));

    $badge = Mockery::mock(UserApplicationBadgeService::class);
    $badge->shouldReceive('label')->twice()->andReturnNull();
    app()->instance(UserApplicationBadgeService::class, $badge);

    $this->actingAs($supervisor)
        ->get('/checks/control?loader_preview=1')
        ->assertOk()
        ->assertDontSee('loader-preview-overlay');

    $this->get('/checks/control')
        ->assertOk()
        ->assertDontSee('loader-preview-overlay')
        ->assertDontSee('window.setTimeout(dismiss, 8000)', false);
});

it('moves to the next unanswered required question and opens review only when required answers are complete', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $control->main = [
        [
            'title' => 'Вход',
            'items' => [
                ['question' => 'Первый вопрос?', 'answer_type' => 'options', 'answer_options_scored' => [['value' => 'yes', 'label' => 'Да', 'points' => 1]]],
                ['question' => 'Второй вопрос?', 'answer_type' => 'options', 'answer_options_scored' => [['value' => 'yes', 'label' => 'Да', 'points' => 1]]],
                ['question' => 'Необязательный вопрос?', 'is_optional' => true, 'answer_type' => 'options', 'answer_options_scored' => [['value' => 'yes', 'label' => 'Да', 'points' => 1]]],
            ],
        ],
        [
            'title' => 'Кухня',
            'items' => [
                ['question' => 'Третий вопрос?', 'answer_type' => 'options', 'answer_options_scored' => [['value' => 'yes', 'label' => 'Да', 'points' => 1]]],
            ],
        ],
    ];
    $control->save();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->assertSet('incompleteQuestionsCount', 3)
        ->assertSee('Дальше')
        ->call('continueForm')
        ->assertSet('openRoomIndex', 0)
        ->assertSet('reviewSheetOpen', false)
        ->assertSet('attemptedSubmit', false)
        ->assertHasNoErrors()
        ->call('setAnswer', 0, 0, 'yes')
        ->call('continueForm')
        ->assertSet('openRoomIndex', 0)
        ->call('setAnswer', 0, 1, 'yes')
        ->call('openRoom', 0)
        ->call('continueForm')
        ->assertSet('openRoomIndex', 1)
        ->assertSet('reviewSheetOpen', false)
        ->assertSet('attemptedSubmit', false)
        ->call('setAnswer', 1, 0, 'yes')
        ->assertSee('Проверить контроль')
        ->call('continueForm')
        ->assertSet('reviewSheetOpen', true)
        ->assertHasNoErrors();
});

it('returns the current CSRF token only to an authorized Focus session', function (): void {
    [$supervisor, $cleaner] = mountControlWorkflow();
    $route = route('page-checks.control.focus-v2.session');
    $this->withSession(['_token' => 'current-focus-csrf-token'])
        ->getJson($route)->assertOk()
        ->assertJsonPath('viewer_id', $supervisor->id)
        ->assertJsonPath('csrf_token', 'current-focus-csrf-token');
    $this->actingAs($cleaner)->getJson($route)->assertForbidden();
});

it('resets the current control answers, draft, and related UI state', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'no')
        ->set('comment', 'Черновой комментарий')
        ->set('attemptedSubmit', true)
        ->set('reviewSheetOpen', true)
        ->set('successSheetOpen', true)
        ->call('saveDraft');

    expect(DB::table('control_response_drafts')->count())->toBe(1);

    $component->call('resetControl')
        ->assertSet('cleaner_id', null)
        ->assertSet('apartment_id', null)
        ->assertSet('comment', '')
        ->assertSet('answers.0.0.selected', '')
        ->assertSet('attemptedSubmit', false)
        ->assertSet('reviewSheetOpen', false)
        ->assertSet('successSheetOpen', false)
        ->assertSet('successMessage', null)
        ->assertSet('draftId', null)
        ->assertSet('draftState', 'idle')
        ->assertSet('hasUnsavedChanges', false)
        ->assertHasNoErrors();

    expect(DB::table('control_response_drafts')->count())->toBe(0);
});

it('lists unanswered required questions in the final check and opens their room', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('openReview')
        ->assertSet('reviewSheetOpen', true)
        ->assertSee('Пунктов для проверки: 1')
        ->assertSee('Ответьте на вопрос')
        ->assertSee('Перейти к вопросу')
        ->call('goToQuestion', 0, 0)
        ->assertSet('reviewSheetOpen', false)
        ->assertSet('openRoomIndex', 0);
});

it('persists corrective fields in a draft and restores them on reload', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'no')
        ->set('answers.0.0.corrective.repeats', true)
        ->set('answers.0.0.corrective.action', 'Проверить замок ещё раз')
        ->set('answers.0.0.corrective.recheck', false)
        ->call('saveDraft');

    expect(json_decode((string) DB::table('control_response_drafts')->value('responses'), true)[0][0]['corrective'])
        ->toMatchArray(['repeats' => true, 'action' => 'Проверить замок ещё раз', 'recheck' => false]);

    Livewire::test('forms.page-control')
        ->assertSet('answers.0.0.corrective.repeats', true)
        ->assertSet('answers.0.0.corrective.action', 'Проверить замок ещё раз')
        ->assertSet('answers.0.0.corrective.recheck', false);
});

it('saves corrective fields for the matching problem on submit', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'no')
        ->set('answers.0.0.corrective.repeats', false)
        ->set('answers.0.0.corrective.action', 'Исправить замок')
        ->set('answers.0.0.corrective.recheck', true)
        ->call('openReview')
        ->assertSet('reviewSheetOpen', true)
        ->call('confirmSubmit')
        ->assertRedirect();

    $responses = json_decode((string) DB::table('control_responses')->value('responses'), true);

    expect($responses[0][0]['corrective'])
        ->toMatchArray(['repeats' => false, 'action' => 'Исправить замок', 'recheck' => true]);
});

it('stores a short video with its Classic control question', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('public');
    Storage::fake('local');

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->create('clip.mp4', 512, 'video/mp4')])
        ->call('finishPhotoUpload', 0, 0)
        ->assertReturned('saved')
        ->assertCount('answers.0.0.media', 1)
        ->call('openReview')
        ->assertSet('reviewSheetOpen', true)
        ->call('confirmSubmit')
        ->assertRedirect();

    $responses = json_decode((string) DB::table('control_responses')->value('responses'), true);
    expect($responses[0][0]['media'])->toHaveCount(1)
        ->and($responses[0][0]['media'][0]['mime'])->toBe('video/mp4');
    expect($responses[0][0]['media'][0]['disk'])->toBe('local');
    Storage::disk('local')->assertExists($responses[0][0]['media'][0]['path']);
});

it('keeps sequential videos in the draft and result when a later upload is rejected', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');
    $firstId = (string) Str::uuid();
    $secondId = (string) Str::uuid();

    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0.'.$firstId.'_1', UploadedFile::fake()->create('first.webm', 32, 'video/webm'))
        ->call('finishPhotoUpload', 0, 0, $firstId, $firstId.'_1')
        ->assertReturned('saved')
        ->set('photoUploads.0.0.'.$secondId.'_1', UploadedFile::fake()->create('second.webm', 48, 'video/webm'))
        ->call('finishPhotoUpload', 0, 0, $secondId, $secondId.'_1')
        ->assertReturned('saved')
        ->set('photoUploads.0.0', [UploadedFile::fake()->create('rejected.pdf', 8, 'application/pdf')])
        ->call('finishPhotoUpload', 0, 0);

    $draftMedia = json_decode((string) DB::table('control_response_drafts')->value('responses'), true)[0][0]['media'];
    expect($draftMedia)->toHaveCount(2)
        ->and(collect($draftMedia)->pluck('upload_id')->all())->toBe([$firstId, $secondId]);
    Storage::disk('local')->assertExists($draftMedia[0]['path']);
    Storage::disk('local')->assertExists($draftMedia[1]['path']);

    $component->assertReturned('Можно загружать только фото и видео')
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    $resultMedia = ControlResponse::query()->sole()->responses[0][0]['media'];
    expect($resultMedia)->toHaveCount(2)
        ->and(collect($resultMedia)->pluck('original_name')->all())->toBe(['first.webm', 'second.webm']);
    foreach ($resultMedia as $file) {
        Storage::disk('local')->assertExists($file['path']);
    }
});

it('isolates saved media between consecutive apartment controls in one Livewire session', function () {
    [, $cleaner, $firstApartment] = mountControlWorkflow();
    Storage::fake('local');
    $secondApartment = DB::table('apartments')->insertGetId([
        'name' => 'Second apartment', 'is_active' => true, 'sort_order' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $firstApartment)
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('Bramante-A.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect()
        ->call('resetControl')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $secondApartment)
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('Mercato-B.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    $responses = ControlResponse::query()->orderBy('id')->get();
    expect($responses)->toHaveCount(2)
        ->and($responses[0]->apartment_id)->toBe($firstApartment)
        ->and($responses[1]->apartment_id)->toBe($secondApartment)
        ->and($responses[0]->responses[0][0]['media'][0]['original_name'])->toBe('Bramante-A.jpg')
        ->and($responses[1]->responses[0][0]['media'][0]['original_name'])->toBe('Mercato-B.jpg')
        ->and($responses[0]->responses[0][0]['media'][0]['path'])->not->toBe($responses[1]->responses[0][0]['media'][0]['path']);
});

it('rejects unsupported Classic attachments', function () {
    mountControlWorkflow();
    Storage::fake('local');

    Livewire::test('forms.page-control')
        ->set('photoUploads.0.0', [UploadedFile::fake()->create('document.pdf', 50, 'application/pdf')])
        ->call('finishPhotoUpload', 0, 0)
        ->assertReturned('Можно загружать только фото и видео')
        ->assertCount('answers.0.0.media', 0)
        ->assertHasErrors('queuedPhotos.0.0');
});

it('recovers from a failed optional Classic upload without losing answers or blocking submission', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');

    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('first.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->assertReturned('saved')
        ->set('photoUploads.0.0', [UploadedFile::fake()->create('document.pdf', 50, 'application/pdf')])
        ->call('finishPhotoUpload', 0, 0)
        ->assertReturned('Можно загружать только фото и видео')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('too-big.jpg')->size(11000)])
        ->call('finishPhotoUpload', 0, 0)
        ->assertReturned('Один файл не должен быть больше 10 МБ')
        ->assertCount('answers.0.0.media', 1)
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('retry.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->assertReturned('saved')
        ->assertCount('answers.0.0.media', 2);

    $component->call('removeQueuedPhoto', 0, 0, 0)
        ->call('removeQueuedPhoto', 0, 0, 0)
        ->assertCount('answers.0.0.media', 0)
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    expect(DB::table('control_responses')->count())->toBe(1)
        ->and(json_decode((string) DB::table('control_responses')->value('responses'), true)[0][0]['selected'])->toBe('yes');
});

it('restores, removes and submits Classic draft media without accepting a foreign path', function () {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    Storage::fake('local');
    Storage::fake('public');

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('first.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->set('photoUploads.0.0', [UploadedFile::fake()->create('clip.mp4', 512, 'video/mp4')])
        ->call('finishPhotoUpload', 0, 0)
        ->call('saveDraft')
        ->assertCount('answers.0.0.media', 2);

    $draftMedia = json_decode((string) DB::table('control_response_drafts')->value('responses'), true)[0][0]['media'];
    expect($draftMedia)->toHaveCount(2);
    Storage::disk('local')->assertExists($draftMedia[0]['path']);
    Storage::disk('local')->assertExists($draftMedia[1]['path']);
    $draftUrl = route('page-checks.control.draft-media', [$control, 0, 0, 0]);
    $this->get($draftUrl)->assertOk();

    $otherSupervisor = User::create(['name' => 'Other', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($otherSupervisor)->get($draftUrl)->assertNotFound();
    Livewire::actingAs($otherSupervisor)->test('forms.page-control')
        ->assertCount('answers.0.0.media', 0)
        ->call('removeQueuedPhoto', 0, 0, 0);
    Storage::disk('local')->assertExists($draftMedia[0]['path']);

    Livewire::actingAs($supervisor)->test('forms.page-control')
        ->assertCount('answers.0.0.media', 2)
        ->call('removeQueuedPhoto', 0, 0, 0)
        ->assertCount('answers.0.0.media', 1)
        ->set('answers.0.0.media', [['disk' => 'public', 'path' => 'controls/'.$control->id.'/foreign.jpg']])
        ->call('saveDraft')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('replacement.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->assertCount('answers.0.0.media', 2)
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    Storage::disk('local')->assertMissing($draftMedia[0]['path']);
    Storage::disk('local')->assertMissing($draftMedia[1]['path']);
    $response = ControlResponse::query()->sole();
    $savedMedia = $response->responses[0][0]['media'];
    expect($savedMedia)->toHaveCount(2)
        ->and(collect($savedMedia)->pluck('mime')->all())->toContain('video/mp4', 'image/jpeg')
        ->and(collect($savedMedia)->pluck('path')->all())->not->toContain('controls/'.$control->id.'/foreign.jpg')
        ->and($response->mediaItems())->toHaveCount(1)
        ->and($response->score_percent)->toBe(100)
        ->and(DB::table('control_response_drafts')->count())->toBe(0);
    foreach ($savedMedia as $media) {
        expect($media['disk'])->toBe('local');
        Storage::disk('local')->assertExists($media['path']);
    }

    $resultUrl = route('page-checks.control.result-media', [$response, 0, 0, 0]);
    $this->actingAs($supervisor)->get($resultUrl)->assertOk();
    $this->actingAs($otherSupervisor)->get($resultUrl)->assertOk();
    $this->actingAs($cleaner)->get($resultUrl)->assertOk();
});

it('lists critical findings first and connects evidence to the exact question', function () {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $this->withoutVite();
    Storage::fake('local');

    $schema = controlWorkflowSchema();
    $schema[] = $schema[0];
    $schema[1]['title'] = 'Спальня';
    $schema[1]['items'][0]['is_critical'] = true;
    $schema[1]['items'][0]['answer_options_scored'][1]['label'] = 'Критическое замечание';

    $path = "controls/{$control->id}/evidence.mp4";
    Storage::disk('local')->put($path, 'Fixture');

    $record = ControlResponse::create([
        'control_id' => $control->id,
        'cleaner_id' => $cleaner->id,
        'supervisor_id' => $supervisor->id,
        'apartment_id' => $apartment,
        'schema_snapshot' => $schema,
        'responses' => [
            [['selected' => 'no', 'custom' => 'Замечание во входной зоне']],
            [['selected' => 'no', 'media' => [['disk' => 'local', 'path' => $path, 'mime' => 'video/mp4']]]],
        ],
        'result_zone' => 'red',
    ]);

    Livewire::actingAs($cleaner)->test('profile.page-check-result', ['controlResponse' => $record])
        ->assertSeeInOrder(['Критическое замечание', 'Замечание во входной зоне'])
        ->assertSeeHtml('data-control-highlight="1-0"')
        ->assertSeeHtml('data-media-group="1-0"')
        ->assertSeeHtml('data-control-highlight="0-0"')
        ->assertDontSee('Все ответы')
        ->assertDontSeeHtml('data-finding-media=');
});

it('persists distinct Classic media comments across draft restore and final submission, then reopens the stored JSON result', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    $this->withoutVite();
    Storage::fake('local');

    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('comment', 'Общее замечание к контролю')
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('first.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('second.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->call('saveMediaComment', 0, 0, 0, '  Следы пыли на полке  ')
        ->call('saveMediaComment', 0, 0, 1, 'Скол на поверхности')
        ->call('openReview')
        ->assertSee('Следы пыли на полке')
        ->assertSee('Скол на поверхности')
        ->call('saveDraft');

    $draftMedia = ControlResponseDraft::query()->sole()->responses[0][0]['media'];
    expect($draftMedia)->toHaveCount(2)
        ->and($draftMedia[0]['comment'])->toBe('Следы пыли на полке')
        ->and($draftMedia[1]['comment'])->toBe('Скол на поверхности');

    Livewire::test('forms.page-control')
        ->assertSet('answers.0.0.media.0.comment', 'Следы пыли на полке')
        ->assertSet('answers.0.0.media.1.comment', 'Скол на поверхности')
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    $response = ControlResponse::query()->sole();
    expect($response->responses[0][0]['media'][0]['comment'])->toBe('Следы пыли на полке')
        ->and($response->responses[0][0]['media'][1]['comment'])->toBe('Скол на поверхности')
        ->and($response->comment)->toBe('Общее замечание к контролю');

    $existingJson = $response->responses;
    $existingJson[0][0]['media'][0]['comment'] = 'Замечание из уже сохранённого JSON';
    $response->forceFill(['responses' => $existingJson])->save();

    $resultUrl = route('page-profile.checks.result', $response);
    $badge = Mockery::mock(UserApplicationBadgeService::class);
    $badge->shouldReceive('label')->andReturnNull();
    app()->instance(UserApplicationBadgeService::class, $badge);
    foreach (['day_off_requests', 'vacation_requests', 'inventory_requests', 'salary_questions', 'schedule_questions', 'feedback_suggestions'] as $tableName) {
        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function ($table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamp('answer_seen_at')->nullable();
                $table->timestamp('answered_at')->nullable();
                $table->text('admin_comment')->nullable();
                $table->string('status')->nullable();
            });
        }
    }

    $previewUrl = route('page-checks.control.result-media', [$response, 0, 0, 0, 'thumbnail' => 1]);

    $this->actingAs($cleaner)->get($resultUrl)
        ->assertOk()
        ->assertSee($previewUrl, false)
        ->assertDontSee('<video src=', false)
        ->assertSee('Замечание из уже сохранённого JSON')
        ->assertSee('Скол на поверхности')
        ->assertSee('Общее замечание к контролю');

    $unauthorized = User::create(['name' => 'Unauthorized', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($unauthorized)->get($resultUrl)->assertOk()->assertSeeHtml('data-result-background="green"');
    $otherCleaner = User::create(['name' => 'Other cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($otherCleaner)->get($resultUrl)->assertForbidden();
    $this->get($previewUrl)->assertForbidden();

    $thumbnail = $this->actingAs($cleaner)->get($previewUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->baseResponse;
    expect($thumbnail->getFile()->getPathname())->not->toBe(Storage::disk($draftMedia[0]['disk'])->path($draftMedia[0]['path']));
});

it('keeps empty photo comments absent and preserves the overall control comment', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('comment', 'Общее замечание')
        ->set('answers.0.0.selected', 'yes')
        ->set('photoUploads.0.0', [UploadedFile::fake()->image('without-comment.jpg')])
        ->call('finishPhotoUpload', 0, 0)
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    $response = ControlResponse::query()->sole();
    expect($response->responses[0][0]['media'][0])->not->toHaveKey('comment')
        ->and($response->comment)->toBe('Общее замечание');
});

it('keeps Focus separate from Classic and restores the same server draft', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();

    expect(route('page-checks.control.focus'))->toContain('/checks/control/focus');

    Livewire::test('forms.page-control-focus')
        ->assertSet('stage', 'setup')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->assertSet('stage', 'questions')
        ->call('setAnswer', 0, 0, 'yes')
        ->call('review')
        ->assertSet('stage', 'review');

    expect(DB::table('control_response_drafts')->where('control_id', $control->id)->count())->toBe(1);

    Livewire::test('forms.page-control-focus')
        ->assertSet('answers.0.0.selected', 'yes')
        ->assertSet('cleaner_id', $cleaner->id)
        ->assertSet('apartment_id', $apartment);

    Livewire::test('forms.page-control')->assertSet('answers.0.0.selected', 'yes');
});

it('persists multiple Focus edits in one confirmed draft revision', function () {
    mountControlWorkflow();

    $component = Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', 2)
        ->set('comment', 'Initial check')
        ->set('answers.0.0.selected', 'yes');

    expect(DB::table('control_response_drafts')->count())->toBe(0);

    $component->call('saveDraft')
        ->assertSet('draftRevision', 1)
        ->assertSet('draftState', 'saved');

    $draft = DB::table('control_response_drafts')->sole();
    $responses = json_decode((string) $draft->responses, true);

    expect((int) $draft->revision)->toBe(1)
        ->and($draft->comment)->toBe('Initial check')
        ->and($responses[0][0]['selected'])->toBe('yes');
});

it('writes the Focus schema snapshot only when it first becomes available', function () {
    [, , , $control] = mountControlWorkflow();
    $focus = Livewire::test('forms.page-control-focus')->call('saveDraft');
    $originalSnapshot = ControlResponseDraft::query()->sole()->schema_snapshot;
    $draftUpdates = [];

    DB::listen(function ($query) use (&$draftUpdates): void {
        if (str_starts_with(strtolower($query->sql), 'update "control_response_drafts"')) {
            $draftUpdates[] = $query->sql;
        }
    });

    $focus->call('setAnswer', 0, 0, 'yes');

    expect(ControlResponseDraft::query()->sole()->schema_snapshot)->toBe($originalSnapshot)
        ->and($draftUpdates)->not->toBeEmpty()
        ->and(collect($draftUpdates)->every(fn (string $sql): bool => ! str_contains($sql, 'schema_snapshot')))->toBeTrue();
});

it('shows all questions in the active Focus room and preserves configured question types and answers', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $control->update(['main' => [[
        'title' => 'Ванная',
        'items' => [
            [
                'question' => 'Полотенца на месте?',
                'answer_type' => 'options',
                'answer_options_scored' => [
                    ['value' => 'complete', 'label' => 'Все на месте', 'points' => 1],
                    ['value' => 'missing', 'label' => 'Не хватает', 'points' => 0],
                ],
            ],
            ['question' => 'Комментарий по ванной', 'answer_type' => 'text'],
            [
                'question' => 'Смеситель исправен?',
                'answer_type' => 'both',
                'custom_answer_label' => 'Что именно не так?',
                'answer_options_scored' => [['value' => 'ok', 'label' => 'Работает', 'points' => 1]],
            ],
        ],
    ], [
        'title' => 'Кухня',
        'items' => [['question' => 'Плита чистая?', 'answer_type' => 'text']],
    ]]]);

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->assertSet('currentRoomIndex', 0)
        ->assertSee('Полотенца на месте?')
        ->assertSee('Комментарий по ванной')
        ->assertSee('Смеситель исправен?')
        ->assertSee('Все на месте')
        ->assertSee('Что именно не так?')
        ->call('setAnswer', 0, 0, 'complete')
        ->set('answers.0.1.custom', 'Без замечаний')
        ->call('goToRoom', 1)
        ->assertSet('currentRoomIndex', 1)
        ->call('goToRoom', 0)
        ->assertSet('currentRoomIndex', 0)
        ->assertSet('answers.0.0.selected', 'complete')
        ->assertSet('answers.0.1.custom', 'Без замечаний');
});

it('keeps Focus on the setup screen until staff, apartment and dates are valid', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control-focus')
        ->call('start')
        ->assertSet('stage', 'setup')
        ->assertHasErrors(['cleaner_id', 'apartment_id'])
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('cleaning_date', '2026-02-30')
        ->set('inspection_date', '2026-03-04')
        ->call('start')
        ->assertSet('stage', 'setup')
        ->assertHasErrors('cleaning_date')
        ->set('cleaning_date', '2026-03-03')
        ->call('start')
        ->assertSet('stage', 'questions')
        ->assertHasNoErrors();
});

it('clears pending Focus upload state when an upload is cancelled', function () {
    mountControlWorkflow();

    Livewire::test('forms.page-control-focus')
        ->call('beginMediaUpload')
        ->assertSet('pendingMediaCount', 1)
        ->call('cancelMediaUpload')
        ->assertSet('pendingMediaCount', 0)
        ->assertHasNoErrors('mediaUpload');
});

it('submits a negative Focus answer without corrective UI while preserving existing scoring once', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->call('setAnswer', 0, 0, 'no')
        ->assertDontSee('Что исправить')
        ->assertDontSee('К проверке ответов')
        ->assertSee('Проверить ответы')
        ->call('review', 0)
        ->assertSet('stage', 'review')
        ->assertSee('Резюме контроля')
        ->set('comment', "Проверьте ключи после уборки.\nОстальное в порядке.")
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('stage', 'done')
        ->assertSet('submitted', true)
        ->call('submit');

    expect(DB::table('control_responses')->count())->toBe(1)
        ->and(DB::table('control_response_drafts')->count())->toBe(0)
        ->and(DB::table('control_responses')->value('penalty_points'))->toBe(1)
        ->and(DB::table('control_responses')->value('result_zone'))->toBe('yellow');

    $response = ControlResponse::query()->sole();
    expect($response->comment)->toBe("Проверьте ключи после уборки.\nОстальное в порядке.");
    Livewire::actingAs($cleaner)->test('profile.page-check-result', ['controlResponse' => $response])
        ->assertSeeInOrder(['Проверьте ключи после уборки.', 'Остальное в порядке.'])
        ->assertDontSee('Все ответы');
});

it('keeps previously saved corrective data when Focus hides that UI', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'no')
        ->set('answers.0.0.corrective.repeats', true)
        ->set('answers.0.0.corrective.action', 'Проверить ключи')
        ->set('answers.0.0.corrective.recheck', false)
        ->call('saveDraft');

    Livewire::test('forms.page-control-focus')
        ->assertSet('answers.0.0.corrective.action', 'Проверить ключи')
        ->call('start')
        ->assertDontSee('Что исправить')
        ->call('review', 0)
        ->call('submit')
        ->assertSet('submitted', true);

    $saved = json_decode((string) DB::table('control_responses')->value('responses'), true);
    expect($saved[0][0]['corrective'])->toMatchArray([
        'repeats' => true, 'action' => 'Проверить ключи', 'recheck' => false,
    ]);
});

it('attaches Focus photo and video to the exact question and restores media in its draft', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    Storage::fake('local');

    $focus = Livewire::test('forms.page-control-focus')
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('room.jpg'))
        ->call('attachMedia', 0, 0)
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4'))
        ->call('attachMedia', 0, 0)
        ->assertSet('pendingMediaCount', 0);

    $media = json_decode((string) DB::table('control_response_drafts')->where('control_id', $control->id)->value('responses'), true)[0][0]['media'];
    expect($media)->toHaveCount(2)
        ->and($media[0]['mime'])->toBe('image/jpeg')
        ->and($media[1]['mime'])->toBe('video/mp4');
    expect($media[0]['disk'])->toBe('local')->and($media[1]['disk'])->toBe('local');
    Storage::disk('local')->assertExists($media[0]['path']);
    Storage::disk('local')->assertExists($media[1]['path']);

    Livewire::test('forms.page-control-focus')->assertCount('savedMedia.0.0', 2);
    $focus->call('removeMedia', 0, 0, 0)->assertCount('savedMedia.0.0', 1);
    Storage::disk('local')->assertMissing($media[0]['path']);

    $focus->set('cleaner_id', $cleaner->id)->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')->call('review')->call('submit')->assertSet('submitted', true);
    $saved = json_decode((string) DB::table('control_responses')->value('responses'), true);
    expect($saved[0][0]['media'])->toHaveCount(1)
        ->and($saved[0][0]['media'][0]['mime'])->toBe('video/mp4');
    Storage::disk('local')->assertExists($saved[0][0]['media'][0]['path']);
});

it('persists Focus media comments without unlocking saved media metadata', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    Storage::fake('local');

    $focus = Livewire::test('forms.page-control-focus')
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('first.jpg'))
        ->call('attachMedia', 0, 0)
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('second.jpg'))
        ->call('attachMedia', 0, 0)
        ->call('saveMediaComment', 0, 0, 0, 'Первое замечание')
        ->call('saveMediaComment', 0, 0, 1, 'Второе замечание');

    $draftMedia = ControlResponseDraft::query()->where('control_id', $control->id)->sole()->responses[0][0]['media'];
    expect($draftMedia)->toHaveCount(2)
        ->and($draftMedia[0]['comment'])->toBe('Первое замечание')
        ->and($draftMedia[1]['comment'])->toBe('Второе замечание');

    $completed = Livewire::test('forms.page-control-focus')
        ->assertSet('savedMedia.0.0.0.comment', 'Первое замечание')
        ->assertSet('savedMedia.0.0.1.comment', 'Второе замечание')
        ->call('review')
        ->assertSee('Первое замечание')
        ->assertSee('Второе замечание')
        ->call('backToSetup')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->call('review')
        ->call('submit')
        ->assertSet('submitted', true)
        ->call('saveMediaComment', 0, 0, 0, 'Позднее изменение')
        ->assertSet('savedMedia.0.0.0.comment', 'Первое замечание');

    $saved = ControlResponse::query()->sole()->responses[0][0]['media'];
    expect($saved)->toHaveCount(2)
        ->and($saved[0]['comment'])->toBe('Первое замечание')
        ->and($saved[1]['comment'])->toBe('Второе замечание')
        ->and($saved[0]['path'])->toBe($draftMedia[0]['path'])
        ->and($saved[1]['path'])->toBe($draftMedia[1]['path'])
        ->and(ControlResponseDraft::query()->count())->toBe(0);
});

it('keeps new Focus media private and serves it only through ownership checked routes', function () {
    [$supervisor, $cleaner, , $control] = mountControlWorkflow();
    Storage::fake('local');
    Storage::fake('public');

    Livewire::test('forms.page-control-focus')
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('private.jpg'))
        ->call('attachMedia', 0, 0);

    $draft = ControlResponseDraft::query()->sole();
    $media = $draft->responses[0][0]['media'][0];
    $draftUrl = route('page-checks.control.draft-media', [
        $control, 0, 0, 0, 'draft_id' => $draft->id,
    ]);

    expect($media['disk'])->toBe('local');
    Storage::disk('local')->assertExists($media['path']);
    Storage::disk('public')->assertMissing($media['path']);
    $this->get($draftUrl)->assertOk();

    $otherCleaner = User::create(['name' => 'Other Cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($otherCleaner)->get($draftUrl)->assertForbidden();

    $this->actingAs($supervisor);
    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', DB::table('apartments')->value('id'))
        ->call('setAnswer', 0, 0, 'yes')
        ->call('review')
        ->call('submit')
        ->assertSet('submitted', true);

    $response = ControlResponse::query()->sole();
    $resultUrl = route('page-checks.control.result-media', [$response, 0, 0, 0]);
    $this->actingAs($cleaner)->get($resultUrl)->assertOk();
    $this->actingAs($otherCleaner)->get($resultUrl)->assertForbidden();
});

it('treats a retried Focus upload acknowledgement as idempotent', function () {
    [, , , $control] = mountControlWorkflow();
    Storage::fake('local');
    $uploadId = 'client-retry-7f92';

    $focus = Livewire::test('forms.page-control-focus')
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('first.jpg'))
        ->call('attachMedia', 0, 0, $uploadId);
    $first = ControlResponseDraft::query()->sole();
    $firstMedia = $first->responses[0][0]['media'];

    $focus->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('retry.jpg'))
        ->call('attachMedia', 0, 0, $uploadId)
        ->assertSet('pendingMediaCount', 0)
        ->assertSet('draftRevision', 1);

    $storedMedia = ControlResponseDraft::query()->sole()->responses[0][0]['media'];
    expect($storedMedia)->toHaveCount(1)
        ->and($storedMedia[0]['path'])->toBe($firstMedia[0]['path'])
        ->and($storedMedia[0]['upload_id'])->toBe($uploadId)
        ->and((int) DB::table('control_response_drafts')->value('revision'))->toBe(1);
});

it('shows a failed Focus draft save instead of claiming success', function () {
    mountControlWorkflow();
    $focus = Livewire::test('forms.page-control-focus');
    Schema::dropIfExists('control_response_drafts');

    $focus->call('setAnswer', 0, 0, 'yes')
        ->assertSet('draftState', 'error')
        ->assertSet('draftError', 'Не удалось сохранить черновик. Повторите сохранение.');
});

it('does not persist client-supplied media paths in Focus', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->set('answers.0.0.media', [['disk' => 'public', 'path' => 'other-file.jpg']])
        ->call('review')
        ->call('submit')
        ->assertSet('submitted', true);

    $responses = json_decode((string) DB::table('control_responses')->value('responses'), true);
    expect($responses[0][0]['media'])->toBe([]);
});

it('handles a larger Focus room without losing its answers', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $room = controlWorkflowSchema()[0];
    $room['items'] = array_fill(0, 25, $room['items'][0]);
    $control->update(['main' => [$room]]);

    Livewire::test('forms.page-control-focus')
        ->assertCount('questions', 25)
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->call('goToQuestion', 0, 24)
        ->assertSet('currentRoomIndex', 0)
        ->call('setAnswer', 0, 24, 'yes')
        ->call('review', 0)
        ->assertSet('stage', 'review')
        ->assertSet('answers.0.24.selected', 'yes');
});

it('keeps a media upload attached to its original question after navigating away', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $room = controlWorkflowSchema()[0];
    $room['items'][] = ['question' => 'Второй вопрос', 'answer_type' => 'text'];
    $control->update(['main' => [$room, ['title' => 'Кухня', 'items' => [['question' => 'Плита', 'answer_type' => 'text']]]]]);
    Storage::fake('local');

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->call('beginMediaUpload')
        ->call('goToRoom', 1)
        ->assertSet('currentRoomIndex', 1)
        ->assertSet('pendingMediaCount', 1)
        ->set('mediaUpload', UploadedFile::fake()->image('first.jpg'))
        ->call('attachMedia', 0, 0)
        ->assertCount('savedMedia.0.0', 1)
        ->assertCount('savedMedia.0.1', 0)
        ->assertSet('pendingMediaCount', 0)
        ->call('goToRoom', 0)
        ->assertSet('currentRoomIndex', 0)
        ->assertSee('Добавить фото или видео')
        ->assertSee('accept="image/jpeg,image/png,image/webp,image/heic,image/heif,video/mp4,video/quicktime,video/webm"', false)
        ->assertDontSee('Загрузка файлов');
});

it('opens the first missing required Focus question and advances past optional questions', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $room = controlWorkflowSchema()[0];
    $room['items'][0]['answer_options_scored'][0]['label'] = 'Все ключи на своих местах и работают без заеданий';
    $room['items'][] = ['question' => 'Где лежат запасные ключи?', 'answer_type' => 'text'];
    $room['items'][] = ['question' => 'Дополнительные замечания', 'answer_type' => 'text', 'is_optional' => true];
    $control->update(['main' => [
        $room,
        ['title' => 'Кухня', 'items' => [['question' => 'Состояние плиты', 'answer_type' => 'text']]],
        ['title' => 'Балкон', 'is_optional' => true, 'items' => [['question' => 'Состояние балкона', 'answer_type' => 'text']]],
    ]]);

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->assertSee('Все ключи на своих местах и работают без заеданий')
        ->assertSet('requiredQuestionsByRoom', [[0, 1], [0]])
        ->call('next')
        ->assertSet('currentRoomIndex', 0)
        ->assertDispatched('focus-question-selected', room: 0, question: 0)
        ->call('setAnswer', 0, 0, 'yes')
        ->set('answers.0.1.custom', '   ')
        ->call('next')
        ->assertSet('currentRoomIndex', 0)
        ->assertDispatched('focus-question-selected', room: 0, question: 1)
        ->set('answers.0.1.custom', 'В верхнем ящике')
        ->call('next')
        ->assertSet('currentRoomIndex', 1)
        ->call('next')
        ->assertSet('currentRoomIndex', 1)
        ->assertDispatched('focus-question-selected', room: 1, question: 0)
        ->set('answers.1.0.custom', 'Плита чистая')
        ->call('next')
        ->assertSet('currentRoomIndex', 2)
        ->call('next')
        ->assertSet('stage', 'review')
        ->assertSet('incompleteQuestions', []);
});

it('resumes Focus at the next incomplete room and returns to review after editing setup', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $control->update(['main' => [
        controlWorkflowSchema()[0],
        ['title' => 'Кухня', 'items' => [['question' => 'Состояние плиты', 'answer_type' => 'text']]],
    ]]);

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->call('setAnswer', 0, 0, 'yes');

    Livewire::test('forms.page-control-focus')
        ->assertSet('answers.0.0.selected', 'yes')
        ->call('start')
        ->assertSet('currentRoomIndex', 1)
        ->set('answers.1.0.custom', 'Плита чистая')
        ->call('next')
        ->assertSet('stage', 'review')
        ->call('backToSetup')
        ->assertSee('Вернуться к проверке')
        ->set('previous_cleaner', 'Предыдущий сотрудник')
        ->call('start')
        ->assertSet('stage', 'review')
        ->assertSet('answers.0.0.selected', 'yes')
        ->assertSet('answers.1.0.custom', 'Плита чистая')
        ->call('submit')
        ->assertSet('stage', 'done')
        ->assertRedirect();

    expect(ControlResponse::query()->sole()->previous_cleaner)->toBe('Предыдущий сотрудник');
});

it('shows missing required questions on Focus review and requires explicit confirmation', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $room = controlWorkflowSchema()[0];
    $room['items'][] = ['question' => 'Дополнительный вопрос', 'answer_type' => 'text'];
    $control->update(['main' => [$room]]);

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->call('submit')
        ->assertSet('submitted', false)
        ->call('start')
        ->call('review', 0)
        ->assertSet('stage', 'review')
        ->assertSee('Дополнительный вопрос')
        ->call('submit')
        ->assertHasErrors('answers.0.1')
        ->assertDispatched('focus-question-selected', room: 0, question: 1)
        ->assertSet('stage', 'questions')
        ->set('answers.0.1.custom', 'Ответ')
        ->call('review', 0)
        ->call('submit')
        ->assertSet('submitted', true);

    expect(DB::table('control_responses')->count())->toBe(1);
});

it('returns from Focus review to the edited answer and validates changed setup data', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    $component = Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->assertSee('Данные проверки')
        ->assertSee('Комнаты контроля')
        ->set('answers.0.0.selected', 'yes')
        ->set('inspection_date', '2000-01-01')
        ->call('review')
        ->assertSet('stage', 'setup')
        ->assertHasErrors('inspection_date')
        ->set('inspection_date', now()->toDateString())
        ->call('start')
        ->assertSet('stage', 'review')
        ->assertSee('Изменить ответ')
        ->assertSee('>Да</span>', false)
        ->call('goToQuestion', 0, 0)
        ->assertDispatched('focus-question-selected', room: 0, question: 0)
        ->set('answers.0.0.selected', 'no')
        ->call('review')
        ->assertSee('>Нет</span>', false);

    expect(ControlResponse::count())->toBe(0);
    $component->call('submit')->assertSet('stage', 'done');
});

it('accepts a 60 MB video in Focus and clears a rejected temporary upload', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');
    config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:102400']]);

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->create('large.mp4', 60 * 1024, 'video/mp4'))
        ->call('attachMedia', 0, 0)
        ->assertHasNoErrors()
        ->assertCount('savedMedia.0.0', 1)
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('too-large.jpg')->size(11 * 1024))
        ->call('attachMedia', 0, 0)
        ->assertHasErrors('mediaUpload')
        ->assertSet('mediaUpload', null)
        ->assertSet('pendingMediaCount', 0)
        ->assertCount('savedMedia.0.0', 1);
});

it('accepts larger files only at the signed Focus upload endpoint', function () {
    [$supervisor, $cleaner] = mountControlWorkflow();
    Storage::fake('local');
    $url = URL::temporarySignedRoute('page-checks.control.focus-upload', now()->addMinutes(5), ['user' => $supervisor->id]);
    $files = fn () => ['files' => [UploadedFile::fake()->create('video.mp4', 60 * 1024, 'video/mp4')]];

    $this->actingAs($cleaner)->post($url, $files())->assertForbidden();
    $this->actingAs($supervisor)->post($url, $files())->assertOk()->assertJsonCount(1, 'paths');
    expect(FileUploadConfiguration::rules())->toContain('max:12288');
});

it('keeps the Focus upload rejection reason and allows retrying the same attachment', function () {
    [$supervisor, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');
    $url = URL::temporarySignedRoute('page-checks.control.focus-upload', now()->addMinutes(5), ['user' => $supervisor->id]);
    $rejection = $this->postJson($url, ['files' => [UploadedFile::fake()->create('document.pdf', 1, 'application/pdf')]])
        ->assertUnprocessable();
    $reason = $rejection->json('errors')['files.0'][0];
    expect($reason)->toContain('Поддерживаются фото');
    $this->postJson($url, ['files' => [UploadedFile::fake()->image('at-limit.jpg')->size(10 * 1024)]])->assertOk();
    $this->postJson($url, ['files' => [UploadedFile::fake()->image('over-limit.jpg')->size(10 * 1024 + 1)]])->assertUnprocessable();

    $focus = Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->call('beginMediaUpload')
        ->call('_uploadErrored', 'mediaUpload', $rejection->getContent(), false)
        ->call('failMediaUpload')
        ->assertReturned($reason)
        ->assertSee($reason)
        ->assertSet('pendingMediaCount', 0);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        $upload = $this->postJson($url, ['files' => [UploadedFile::fake()->image('retry.jpg')]])->assertOk();
        $focus->call('beginMediaUpload')
            ->call('_finishUpload', 'mediaUpload', $upload->json('paths'), false, false)
            ->call('attachMedia', 0, 0, 'retried-attachment')
            ->assertHasNoErrors()
            ->assertCount('savedMedia.0.0', 1);
    }

    $video = new UploadedFile(base_path('tests/Fixtures/ControlMedia/green.mp4'), 'green.mp4', null, null, true);
    $upload = $this->postJson($url, ['files' => [$video]])->assertOk();
    $focus->call('beginMediaUpload')
        ->call('_finishUpload', 'mediaUpload', $upload->json('paths'), false, false)
        ->call('attachMedia', 0, 0, 'video-attachment')
        ->assertHasNoErrors();

    $reopened = Livewire::test('forms.page-control-focus')->assertCount('savedMedia.0.0', 2);
    $media = $reopened->get('savedMedia')[0][0];
    expect(Storage::disk('local')->get($media[1]['path']))->toBe(file_get_contents($video->getPathname()));
});

it('saves a Focus photo while a video upload remains pending', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('local');

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start')
        ->call('beginMediaUpload', 'videoUpload')
        ->call('beginMediaUpload')
        ->assertSet('pendingMediaCount', 2)
        ->set('mediaUpload', UploadedFile::fake()->image('photo.jpg'))
        ->call('attachMedia', 0, 0, 'photo')
        ->assertReturned(true)
        ->assertSet('pendingMediaCount', 1)
        ->assertCount('savedMedia.0.0', 1)
        ->call('beginMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->image('retry.jpg'))
        ->call('attachMedia', 0, 0, 'photo')
        ->assertReturned(true)
        ->assertSet('pendingMediaCount', 1)
        ->call('cancelMediaUpload')
        ->assertSet('pendingMediaCount', 1)
        ->set('videoUpload', UploadedFile::fake()->create('video.mp4', 64, 'video/mp4'))
        ->call('attachMedia', 0, 0, 'video', 'videoUpload')
        ->assertReturned(true)
        ->assertSet('pendingMediaCount', 0)
        ->assertCount('savedMedia.0.0', 2);
});

it('saves Focus changes in the background and retains revision checks', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    $first = Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('start');
    $stale = Livewire::test('forms.page-control-focus');

    $first->set('answers.0.0.selected', 'yes')
        ->call('saveDraft', true)
        ->assertReturned(true);
    $stale->set('answers.0.0.selected', 'no')
        ->call('saveDraft', true)
        ->assertReturned(false)
        ->assertHasErrors('draft');

    expect(ControlResponseDraft::query()->sole()->responses[0][0]['selected'])->toBe('yes');
});

it('blocks Focus submission while media is pending and rejects unsupported uploads', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();
    Storage::fake('public');

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes')
        ->call('beginMediaUpload')
        ->call('review')
        ->assertSee('Есть незавершённые загрузки')
        ->call('submit')
        ->assertHasErrors('mediaUpload')
        ->assertSet('submitted', false)
        ->call('failMediaUpload')
        ->set('mediaUpload', UploadedFile::fake()->create('document.pdf', 50, 'application/pdf'))
        ->call('attachMedia', 0, 0)
        ->assertHasErrors('mediaUpload')
        ->assertSet('draftState', 'error')
        ->assertCount('savedMedia.0.0', 0);

    expect(DB::table('control_responses')->count())->toBe(0);
});

it('denies Focus to staff who cannot conduct control', function () {
    mountControlWorkflow();
    $cleaner = User::query()->where('role', 'cleaner')->firstOrFail();

    Livewire::actingAs($cleaner)->test('forms.page-control-focus')->assertForbidden();
});

it('denies Classic to staff who cannot conduct control', function () {
    mountControlWorkflow();
    $cleaner = User::query()->where('role', 'cleaner')->firstOrFail();

    Livewire::actingAs($cleaner)->test('forms.page-control')->assertForbidden();
});

it('restores and submits a large Classic draft across six rooms', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $rooms = [];
    $answers = [];

    for ($roomIndex = 0; $roomIndex < 6; $roomIndex++) {
        $items = [];
        for ($questionIndex = 0; $questionIndex < 14; $questionIndex++) {
            $type = ['options', 'text', 'both'][$questionIndex % 3];
            $items[] = [
                'question' => str_repeat('Проверить состояние помещения и оборудования. ', 8).($questionIndex + 1),
                'answer_type' => $type,
                'answer_options_scored' => $type === 'text' ? [] : [
                    ['value' => 'yes', 'label' => 'Да', 'points' => 1],
                    ['value' => 'no', 'label' => 'Нет', 'points' => 0],
                ],
                'is_optional' => $questionIndex === 13,
            ];
            $answers[$roomIndex][$questionIndex] = [
                'selected' => $type === 'text' ? '' : 'yes',
                'custom' => $type === 'text' ? 'Проверено' : '',
            ];
        }
        $rooms[] = ['title' => 'Комната '.($roomIndex + 1), 'items' => $items, 'is_optional' => $roomIndex === 5];
    }
    $control->update(['main' => $rooms]);

    Livewire::test('forms.page-control')
        ->assertCount('rooms', 6)
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers', $answers)
        ->call('saveDraft')
        ->assertSet('draftState', 'saved');

    Livewire::test('forms.page-control')
        ->assertSet('answers.4.12.selected', 'yes')
        ->assertSet('answers.2.10.custom', 'Проверено')
        ->call('openReview')
        ->assertSet('reviewSheetOpen', true)
        ->call('confirmSubmit')
        ->assertRedirect();

    expect(DB::table('control_responses')->count())->toBe(1)
        ->and(DB::table('control_response_drafts')->count())->toBe(0)
        ->and(json_decode((string) DB::table('control_responses')->value('responses'), true))->toHaveCount(6);
});

it('persists the latest rapid answer edits together and restores them after reload', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $rooms = [];

    for ($roomIndex = 0; $roomIndex < 2; $roomIndex++) {
        $items = [];
        for ($questionIndex = 0; $questionIndex < 5; $questionIndex++) {
            $items[] = [
                'question' => "Комната {$roomIndex}, вопрос {$questionIndex}?",
                'answer_type' => 'options',
                'answer_options_scored' => [
                    ['value' => 'yes', 'label' => 'Да', 'points' => 1],
                    ['value' => 'no', 'label' => 'Нет', 'points' => 0],
                ],
            ];
        }
        $rooms[] = ['title' => 'Комната '.($roomIndex + 1), 'items' => $items];
    }
    $control->update(['main' => $rooms]);

    $component = Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment);

    foreach (range(0, 4) as $questionIndex) {
        $component->set("answers.0.{$questionIndex}.selected", 'yes');
    }
    foreach (range(0, 4) as $questionIndex) {
        $component->set("answers.1.{$questionIndex}.selected", 'no');
    }

    $component
        ->set('answers.0.0.selected', 'no')
        ->set('answers.0.0.selected', 'yes')
        ->call('saveDraftAuto')
        ->assertReturned('saved')
        ->assertSet('draftState', 'saved');

    $stored = json_decode((string) DB::table('control_response_drafts')->value('responses'), true);

    expect($stored[0][0]['selected'])->toBe('yes')
        ->and($stored[0][4]['selected'])->toBe('yes')
        ->and($stored[1][0]['selected'])->toBe('no')
        ->and($stored[1][4]['selected'])->toBe('no');

    $component
        ->set('answers.0.0.selected', 'no')
        ->call('toggleRoom', 1)
        ->assertReturned('saved')
        ->assertSet('openRoomIndex', 1);

    $stored = json_decode((string) DB::table('control_response_drafts')->value('responses'), true);

    expect($stored[0][0]['selected'])->toBe('no')
        ->and($stored[0][4]['selected'])->toBe('yes')
        ->and($stored[1][0]['selected'])->toBe('no')
        ->and($stored[1][4]['selected'])->toBe('no');

    Livewire::test('forms.page-control')
        ->assertSet('answers.0.0.selected', 'no')
        ->assertSet('answers.0.4.selected', 'yes')
        ->assertSet('answers.1.0.selected', 'no')
        ->assertSet('answers.1.4.selected', 'no');
});

it('restores a legacy Focus draft only when its saved schema snapshot matches', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $rooms = $control->main;
    $now = now();

    DB::table('control_response_drafts')->insert([
        'control_id' => $control->id,
        'supervisor_id' => auth()->id(),
        'cleaner_id' => $cleaner->id,
        'apartment_id' => $apartment,
        'cleaning_date' => $now->toDateString(),
        'inspection_date' => $now->toDateString(),
        'responses' => json_encode([[['selected' => 'yes', 'custom' => '', 'media' => []]]], JSON_THROW_ON_ERROR),
        'schema_snapshot' => json_encode($rooms, JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    Livewire::test('forms.page-control-focus')
        ->assertSet('answers.0.0.selected', 'yes')
        ->assertSet('cleaner_id', $cleaner->id)
        ->assertSet('apartment_id', $apartment)
        ->call('saveDraft')
        ->assertSet('draftState', 'saved');

    $draft = DB::table('control_response_drafts')->first();
    expect($draft->schema_version)->toBe((new ControlSchema((int) $control->id, $rooms))->version())
        ->and($draft->revision)->toBe(1)
        ->and($draft->run_id)->not->toBeNull();
});

it('preserves an incompatible Focus draft and starts a separate blank run', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $oldRooms = $control->main;
    $now = now();

    $oldDraftId = DB::table('control_response_drafts')->insertGetId([
        'control_id' => $control->id,
        'supervisor_id' => auth()->id(),
        'cleaner_id' => $cleaner->id,
        'apartment_id' => $apartment,
        'cleaning_date' => $now->toDateString(),
        'inspection_date' => $now->toDateString(),
        'responses' => json_encode([[['selected' => 'yes', 'custom' => 'old answer', 'media' => []]]], JSON_THROW_ON_ERROR),
        'schema_snapshot' => json_encode($oldRooms, JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $control->update(['main' => [[
        'title' => 'Вход',
        'items' => [
            ...$oldRooms[0]['items'],
            [
                'question' => 'Новый вопрос?',
                'answer_type' => 'options',
                'answer_options_scored' => [['value' => 'yes', 'label' => 'Да', 'points' => 1]],
            ],
        ],
    ]]]);

    Livewire::test('forms.page-control-focus')
        ->assertSet('draftSchemaConflict', true)
        ->assertSet('answers.0.0.selected', '')
        ->assertSet('cleaner_id', null)
        ->call('startNewDraft')
        ->assertSet('draftSchemaConflict', false)
        ->assertSet('answers.0.0.selected', '');

    $oldDraft = DB::table('control_response_drafts')->where('id', $oldDraftId)->first();
    $newDraft = DB::table('control_response_drafts')->where('state', 'active')->first();

    expect($oldDraft->state)->toBe('conflict')
        ->and(json_decode($oldDraft->responses, true)[0][0]['selected'])->toBe('yes')
        ->and($newDraft)->not->toBeNull()
        ->and($newDraft->id)->not->toBe($oldDraftId)
        ->and(json_decode($newDraft->responses, true)[0][0]['selected'])->toBe('');
});

it('rejects a stale Focus draft revision without overwriting the latest answers', function () {
    [, , , $control] = mountControlWorkflow();
    $runId = (string) Str::uuid();
    $schemaVersion = (new ControlSchema((int) $control->id, $control->main))->version();
    $now = now();
    $draftId = DB::table('control_response_drafts')->insertGetId([
        'control_id' => $control->id,
        'supervisor_id' => auth()->id(),
        'responses' => json_encode([[['selected' => 'no']]], JSON_THROW_ON_ERROR),
        'schema_snapshot' => json_encode($control->main, JSON_THROW_ON_ERROR),
        'schema_version' => $schemaVersion,
        'run_id' => $runId,
        'revision' => 4,
        'state' => 'active',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    expect(fn () => app(ControlRunManager::class)->saveDraft(
        controlId: (int) $control->id,
        supervisorId: (int) auth()->id(),
        runId: $runId,
        expectedRevision: 3,
        draftId: $draftId,
        schemaVersion: $schemaVersion,
        attributes: ['responses' => [['selected' => 'yes']]],
    ))->toThrow(ValidationException::class);

    expect(json_decode((string) DB::table('control_response_drafts')->where('id', $draftId)->value('responses'), true)[0][0]['selected'])
        ->toBe('no');
});

it('makes Focus submission idempotent per run while allowing a new run for the same control', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $manager = app(ControlRunManager::class);
    $schemaVersion = (new ControlSchema((int) $control->id, $control->main))->version();
    $attributes = [
        'cleaner_id' => $cleaner->id,
        'apartment_id' => $apartment,
        'cleaning_date' => now()->toDateString(),
        'inspection_date' => now()->toDateString(),
        'responses' => [],
        'schema_snapshot' => $control->main,
        'total_points' => 0,
        'max_points' => 0,
        'score_percent' => 0,
        'penalty_points' => 0,
        'errors_count' => 0,
        'has_critical_failure' => false,
        'result_zone' => 'green',
        'result_zone_reason' => 'Ошибок нет',
        'status' => ControlResponse::STATUS_SENT,
        'sent_at' => now(),
    ];
    $firstRun = (string) Str::uuid();
    $created = 0;
    $callback = function (ControlResponse $response) use (&$created): void {
        $created++;
    };

    $first = $manager->submitOnce(
        controlId: (int) $control->id,
        supervisorId: (int) auth()->id(),
        runId: $firstRun,
        schemaVersion: $schemaVersion,
        expectedRevision: 0,
        draftId: null,
        attributes: $attributes,
        afterCreate: $callback,
    );
    $retry = $manager->submitOnce(
        controlId: (int) $control->id,
        supervisorId: (int) auth()->id(),
        runId: $firstRun,
        schemaVersion: $schemaVersion,
        expectedRevision: 0,
        draftId: null,
        attributes: $attributes,
        afterCreate: $callback,
    );
    $secondRun = $manager->submitOnce(
        controlId: (int) $control->id,
        supervisorId: (int) auth()->id(),
        runId: (string) Str::uuid(),
        schemaVersion: $schemaVersion,
        expectedRevision: 0,
        draftId: null,
        attributes: $attributes,
        afterCreate: $callback,
    );

    $otherSupervisor = User::create([
        'name' => 'Other Supervisor',
        'role' => 'supervisor',
        'status' => 'approved',
        'is_active' => true,
    ]);

    expect(fn () => $manager->submitOnce(
        controlId: (int) $control->id,
        supervisorId: (int) $otherSupervisor->id,
        runId: $firstRun,
        schemaVersion: $schemaVersion,
        expectedRevision: 0,
        draftId: null,
        attributes: $attributes,
        afterCreate: $callback,
    ))->toThrow(ValidationException::class);

    expect($retry->id)->toBe($first->id)
        ->and($secondRun->id)->not->toBe($first->id)
        ->and($created)->toBe(2)
        ->and(DB::table('control_responses')->count())->toBe(2);
});

it('rejects a client supplied option that is not in the canonical Focus schema', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->set('answers.0.0.selected', 'forged-value')
        ->call('review')
        ->assertDispatched('focus-question-selected', room: 0, question: 0)
        ->call('submit')
        ->assertSet('submitted', false)
        ->assertHasErrors('answers.0.0');

    expect(DB::table('control_responses')->count())->toBe(0);
});

it('does not restore a conflict draft into Classic Control', function () {
    [, , , $control] = mountControlWorkflow();
    $now = now();
    DB::table('control_response_drafts')->insert([
        'control_id' => $control->id,
        'supervisor_id' => auth()->id(),
        'responses' => json_encode([[['selected' => 'yes']]], JSON_THROW_ON_ERROR),
        'schema_snapshot' => json_encode($control->main, JSON_THROW_ON_ERROR),
        'state' => 'conflict',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    Livewire::test('forms.page-control')
        ->assertSet('answers.0.0.selected', '')
        ->assertSet('draftState', 'idle');
});
it('keeps shared Focus drafts revision-safe when Classic saves them', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();

    $staleFocus = Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'yes');

    $before = DB::table('control_response_drafts')->first();
    expect((int) $before->revision)->toBeGreaterThan(0);

    Livewire::test('forms.page-control')
        ->set('answers.0.0.selected', 'no')
        ->call('saveDraftAuto')
        ->assertSet('draftState', 'saved');

    $after = DB::table('control_response_drafts')->first();
    $storedAnswer = json_decode((string) $after->responses, true)[0][0];

    expect((int) $after->revision)->toBeGreaterThan((int) $before->revision)
        ->and($after->schema_version)->toBe((new ControlSchema((int) $control->id, $control->main))->version())
        ->and($storedAnswer['question_id'])->toBe((new ControlSchema((int) $control->id, $control->main))->questionIds()[0][0])
        ->and($storedAnswer['selected'])->toBe('no');

    $staleFocus->call('setAnswer', 0, 0, 'yes')->assertSet('draftState', 'error');

    expect(json_decode((string) DB::table('control_response_drafts')->first()->responses, true)[0][0]['selected'])
        ->toBe('no');
});
it('produces the same result for identical Classic and Focus answers', function () {
    [, $cleaner, $apartment] = mountControlWorkflow();

    Livewire::test('forms.page-control')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'no')
        ->call('openReview')
        ->call('confirmSubmit')
        ->assertRedirect();

    $classic = DB::table('control_responses')->first();

    Livewire::test('forms.page-control-focus')
        ->set('cleaner_id', $cleaner->id)
        ->set('apartment_id', $apartment)
        ->call('setAnswer', 0, 0, 'no')
        ->call('start')
        ->call('review')
        ->call('submit')
        ->assertSet('submitted', true);

    $focus = DB::table('control_responses')->where('id', '<>', $classic->id)->first();
    $scoreFields = [
        'total_points',
        'max_points',
        'score_percent',
        'penalty_points',
        'errors_count',
        'has_critical_failure',
        'result_zone',
        'result_zone_reason',
    ];

    expect(collect($focus)->only($scoreFields)->all())->toBe(collect($classic)->only($scoreFields)->all());
});

it('renders all fifty nine Focus questions without serializing the canonical array into Livewire state', function () {
    [, , , $control] = mountControlWorkflow();
    $rooms = [];
    $counts = [6, 7, 6, 7, 6, 7, 6, 7, 7];

    foreach ($counts as $roomIndex => $count) {
        $items = [];
        for ($questionIndex = 0; $questionIndex < $count; $questionIndex++) {
            $items[] = [
                'question' => "Проверить объект {$roomIndex}-{$questionIndex}",
                'answer_type' => 'options',
                'answer_options_scored' => [
                    ['value' => 'yes', 'label' => 'Да', 'points' => 1],
                    ['value' => 'no', 'label' => 'Нет', 'points' => 0],
                ],
            ];
        }
        $rooms[] = ['title' => "Комната {$roomIndex}", 'items' => $items];
    }

    $control->update(['main' => $rooms]);
    $component = Livewire::test('forms.page-control-focus');
    $snapshot = json_encode($component->snapshot, JSON_THROW_ON_ERROR);
    $data = $component->getData();

    expect($component->get('rooms'))->toHaveCount(9)
        ->and(collect($component->get('rooms'))->sum(fn (array $room): int => count($room['items'])))->toBe(59)
        ->and($data)->not->toHaveKey('rooms')
        ->and($data)->not->toHaveKey('savedMedia')
        ->and(strlen($snapshot))->toBeLessThan(20000);
});

it('deletes only the selected control responses in the admin table', function () {
    [, $cleaner, $apartment, $control] = mountControlWorkflow();
    $admin = User::create(['name' => 'Admin', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $attributes = ['control_id' => $control->id, 'cleaner_id' => $cleaner->id, 'apartment_id' => $apartment];
    $selected = ControlResponse::create($attributes);
    $retained = ControlResponse::create($attributes);

    Livewire::test(ListControlResponses::class)
        ->assertTableBulkActionVisible('delete')
        ->mountTableBulkAction('delete', [$selected])
        ->assertTableBulkActionMounted('delete')
        ->callMountedTableBulkAction()
        ->assertHasNoErrors();

    $this->assertModelMissing($selected);
    $this->assertModelExists($retained);
});

it('resets only the current owned Focus V2 draft and rejects stale writes', function (): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();
    $draft = ControlResponseDraft::query()->sole();
    $reset = [
        'control_id' => $control->id,
        'run_id' => $draft->run_id,
        'draft_id' => $draft->id,
        'expected_revision' => 0,
    ];

    $url = route('page-checks.control.focus-v2.reset');
    $this->postJson($url, $reset)->assertConflict();
    $reset['expected_revision'] = 1;
    $this->actingAs($cleaner)->postJson($url, $reset)->assertForbidden();
    $this->actingAs($supervisor)->postJson($url, $reset)->assertOk()->assertJsonPath('reset', true);
    $this->postJson($url, $reset)->assertOk();
    expect($draft->fresh()->state)->toBe('discarded')
        ->and(ControlResponse::count())->toBe(0);
    $this->postJson(route('page-checks.control.focus-v2.draft'), [...$payload, 'draft_id' => $draft->id, 'expected_revision' => 1])->assertConflict();
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertOk()
        ->assertJsonPath('run.draft_id', null)->assertJsonPath('answers.0.0.selected', '');
});


it('allows resetting a Focus V2 draft with an unfinished media upload', function (): void {
    [, , $control, $draft] = focusV2MediaFixture();
    $upload = focusV2MediaStartPayload($control, $draft, focusV2SamplePng());
    $this->postJson(route('page-checks.control.focus-v2.media.start'), $upload)->assertOk();
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertOk()
        ->assertJsonPath('pending_uploads.0.upload_id', $upload['upload_id']);

    $this->postJson(route('page-checks.control.focus-v2.reset'), [
        'control_id' => $control->id, 'draft_id' => $draft->id,
        'run_id' => $draft->run_id, 'expected_revision' => $draft->revision,
    ])->assertOk()->assertJsonPath('reset', true);

    expect($draft->fresh()->state)->toBe('discarded');
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertOk()
        ->assertJsonPath('run.draft_id', null)->assertJsonCount(0, 'pending_uploads');
    $this->postJson(route('page-checks.control.focus-v2.media.start'), [
        ...$upload, 'upload_id' => (string) Str::uuid(),
    ])->assertNotFound();
    // Existing upload IDs must also be unusable after the draft is discarded.
    $this->getJson(route('page-checks.control.focus-v2.media.status', $upload['upload_id']))->assertNotFound();
    focusV2PutChunk($upload['upload_id'], focusV2SamplePng())->assertNotFound();
});

it('resets an owned conflicting Focus V2 draft without deleting old answers', function (?string $runId): void {
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $oldAnswers = [[['selected' => 'yes', 'media' => [['path' => 'old.jpg']]]]];
    $draft = ControlResponseDraft::create([
        'control_id' => $control->id,
        'supervisor_id' => $supervisor->id,
        'run_id' => $runId,
        'revision' => 2,
        'state' => 'active',
        'schema_version' => str_repeat('0', 64),
        'responses' => $oldAnswers,
    ]);
    $identity = $this->getJson(route('page-checks.control.focus-v2.bootstrap'))
        ->assertOk()->assertJsonPath('run.schema_conflict', true)
        ->json('run.reset_identity');
    $payload = ['control_id' => $control->id, ...$identity];
    $url = route('page-checks.control.focus-v2.reset');
    $this->postJson($url, [...$payload, 'expected_revision' => 1])->assertConflict();
    $other = User::create(['name' => 'Other supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($other)->postJson($url, $payload)->assertConflict();
    $this->actingAs($supervisor)->postJson($url, $payload)->assertOk();
    $this->postJson($url, $payload)->assertOk();
    expect($draft->fresh()->state)->toBe('discarded')
        ->and($draft->fresh()->responses)->toBe($oldAnswers);
    $this->getJson(route('page-checks.control.focus-v2.bootstrap'))->assertOk()
        ->assertJsonPath('run.schema_conflict', false)
        ->assertJsonPath('run.draft_id', null);
})->with([
    'versioned draft' => ['a46ca3bb-3651-41a5-8278-20ce01111c9c'],
    'legacy draft without UUID' => [null],
]);

it('does not let media requests exhaust the Focus V2 submission rate limit', function (): void {
    Queue::fake();
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $cleaner->forceFill(['telegram_id' => 'focus-v2-rate-limit-test'])->save();
    $this->postJson(route('page-checks.control.focus-v2.draft'), focusV2DraftSavePayload($control, $cleaner, $apartment))
        ->assertOk();

    // Even rejected requests consume the route's throttle budget.
    // Thirty-one media requests must not consume the submit budget of 20.
    for ($i = 0; $i < 31; $i++) {
        $this->postJson(route('page-checks.control.focus-v2.media.start'), [])->assertUnprocessable();
    }

    $draft = ControlResponseDraft::query()->sole();
    $final = focusV2FinalPayload($draft);
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)
        ->assertOk()->assertJsonPath('submitted', true);

    // Keep the existing submission protection (including replay attempts).
    for ($i = 1; $i < 20; $i++) {
        $this->postJson(route('page-checks.control.focus-v2.submit'), [])->assertUnprocessable();
    }
    $this->postJson(route('page-checks.control.focus-v2.submit'), [])->assertStatus(429);
    $this->postJson(route('page-checks.control.focus-v2.media.start'), [])->assertUnprocessable();
    expect(ControlResponse::count())->toBe(1);
});


it('keeps recommendations private until publication and derives one pending record per control', function (bool $deferred, string $text): void {
    Queue::fake();
    (require database_path('migrations/2026_12_13_233500_create_control_recommendation_drafts_table.php'))->up();
    (require database_path('migrations/2026_12_13_233501_add_kind_to_control_completion_notifications.php'))->up();
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $cleaner->forceFill(['telegram_id' => 'recommendations-test-chat'])->save();
    $other = User::create(['name' => 'Other supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $payload['setup']['comment'] = $text;
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();
    $draft = ControlResponseDraft::query()->sole();
    $final = focusV2FinalPayload($draft) + ['recommendations_deferred' => $deferred];
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)->assertOk()->assertJsonPath('replayed', true);

    $response = ControlResponse::query()->sole();
    $service = app(\App\Services\Controls\ControlRecommendations::class);
    expect($response->comment)->toBe($deferred ? '' : $text)
        ->and($service->pending($supervisor)->count())->toBe($deferred ? 1 : 0)
        ->and($service->pending($other)->count())->toBe(0)
        ->and($service->pending($cleaner)->count())->toBe(0)
        ->and($service->canEdit($cleaner, $response))->toBeFalse()
        ->and($service->canEdit($other, $response))->toBeFalse()
        ->and(ControlCompletionNotification::query()->where('kind', 'completion')->count())->toBe(1)
        ->and(ControlCompletionNotification::query()->where('kind', 'recommendations')->count())->toBe(! $deferred && $text !== '' ? 1 : 0);

    if ($deferred) {
        Livewire::actingAs($supervisor)->test('profile.page-check-result', ['controlResponse' => $response->fresh()])
            ->assertSee('Продолжить заполнение')
            ->assertSeeHtml('data-result-background="'.$response->result_zone.'"');
        expect($service->draft($supervisor, $response)->body)->toBe($text);
        $service->save($supervisor, $response, 'Новый приватный черновик', false);
        expect($response->fresh()->comment)->toBe('')
            ->and($service->pending($supervisor)->count())->toBe(1);
        $this->actingAs($cleaner);
        Livewire::test('profile.page-check-result', ['controlResponse' => $response->fresh()])
            ->assertDontSee('Новый приватный черновик')
            ->call('editRecommendations')->assertForbidden();
        $this->postJson(route('control-recommendations.save', $response), ['body' => 'Запрещено', 'publish' => true])->assertForbidden();
        $this->actingAs($other)->postJson(route('control-recommendations.save', $response), ['body' => 'Чужой черновик', 'publish' => false])->assertForbidden();
        $this->actingAs($supervisor)->postJson(route('control-recommendations.save', $response), ['body' => 'Продолженный черновик', 'publish' => false])->assertOk();
        expect($service->draft($supervisor, $response)->body)->toBe('Продолженный черновик')
            ->and($response->fresh()->comment)->toBe('');
    }

    $this->actingAs($supervisor)->postJson(route('control-recommendations.save', $response), ['body' => '', 'publish' => true])->assertUnprocessable();
    $this->postJson(route('control-recommendations.save', $response), ['body' => 'Опубликованные рекомендации', 'publish' => true])->assertOk();
    expect($response->fresh()->comment)->toBe('Опубликованные рекомендации')
        ->and($service->pending($supervisor)->count())->toBe(0)
        ->and(ControlCompletionNotification::query()->where('kind', 'recommendations')->count())->toBe(1);

    $service->save($supervisor, $response, 'Правки к публикации', false);
    expect($response->fresh()->comment)->toBe('Опубликованные рекомендации')
        ->and($service->pending($supervisor)->count())->toBe(1);
    $service->save($supervisor, $response, 'Правки к публикации', true);
    expect($response->fresh()->comment)->toBe('Правки к публикации')
        ->and($service->pending($supervisor)->count())->toBe(0)
        ->and(ControlCompletionNotification::query()->where('kind', 'recommendations')->count())->toBe(1);
})->with([
    'empty without deferral' => [false, ''],
    'text without deferral' => [false, 'Рекомендации'],
    'empty deferred' => [true, ''],
    'text deferred' => [true, 'Приватный черновик'],
]);


it('uploads a recommendation photo in chunks and exposes it only after publication', function (): void {
    Queue::fake();
    Storage::fake('local');
    (require database_path('migrations/2026_12_13_233500_create_control_recommendation_drafts_table.php'))->up();
    (require database_path('migrations/2026_12_14_230000_create_control_recommendation_media_table.php'))->up();
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();
    $draft = ControlResponseDraft::query()->sole();
    $this->postJson(route('page-checks.control.focus-v2.submit'), focusV2FinalPayload($draft) + ['recommendations_deferred' => true])->assertOk();
    $response = ControlResponse::query()->sole();
    $file = UploadedFile::fake()->image('instruction.jpg');
    $content = file_get_contents($file->getRealPath());
    $upload = (string) \Illuminate\Support\Str::uuid();
    $url = route('control-recommendations.media.chunk', [$response->id, $upload, 0]);
    $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/octet-stream',
        'HTTP_X_UPLOAD_SIZE' => (string) strlen($content), 'HTTP_X_UPLOAD_NAME' => 'instruction.jpg'];
    $this->actingAs($cleaner)->call('PUT', $url, [], [], [], $headers, $content)->assertForbidden();
    $firstChunk = str_repeat('x', 512 * 1024);
    $largeHeaders = array_replace($headers, ['HTTP_X_UPLOAD_NAME' => 'instruction.mp4', 'HTTP_X_UPLOAD_SIZE' => (string) (256 * 1024 * 1024)]);
    $this->actingAs($supervisor)->call('PUT', $url, [], [], [], array_replace($largeHeaders, ['HTTP_X_UPLOAD_SIZE' => (string) (256 * 1024 * 1024 + 1)]), $firstChunk)->assertStatus(422);
    $this->actingAs($supervisor)->call('PUT', $url, [], [], [], $largeHeaders, $firstChunk)->assertOk()->assertJsonPath('complete', false);
    $this->actingAs($supervisor)->call('PUT', $url, [], [], [], $headers, $content)
        ->assertOk()->assertJsonPath('complete', true)->assertJsonPath('media.0.published', false);
    $media = \App\Models\ControlRecommendationMedia::query()->sole();
    Storage::disk('local')->assertExists($media->path);
    $viewUrl = route('control-recommendations.media.show', [$response->id, $media->id]);
    $this->actingAs($cleaner)->get($viewUrl)->assertForbidden();
    expect(app(\App\Services\Controls\ControlRecommendations::class)->media($response))->toBe([]);
    $this->actingAs($cleaner)->get($viewUrl.'?download=1')->assertForbidden();
    $this->actingAs($supervisor)->get($viewUrl)->assertOk();
    $this->get($viewUrl.'?download=1')->assertDownload('instruction.jpg');
    $this->postJson(route('control-recommendations.save', $response), ['body' => 'Instruction', 'publish' => true])->assertOk();
    $admin = User::create(['name' => 'Media admin', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($admin)->get($viewUrl.'?download=1')->assertDownload('instruction.jpg');
    expect($media->fresh()->published_at)->not->toBeNull();
    $this->deleteJson(route('control-recommendations.media.destroy', [$response->id, $media->id]))->assertStatus(409);
    $this->actingAs($cleaner)->get($viewUrl)->assertOk();
});


it('carries media uploaded in the control summary into the recommendation result without publishing a deferred draft', function (): void {
    Queue::fake();
    Storage::fake('local');
    (require database_path('migrations/2026_12_13_233500_create_control_recommendation_drafts_table.php'))->up();
    (require database_path('migrations/2026_12_14_230000_create_control_recommendation_media_table.php'))->up();
    (require database_path('migrations/2026_12_14_235500_create_control_draft_recommendation_media_table.php'))->up();
    [$supervisor, $cleaner, $apartment, $control] = mountControlWorkflow();
    $payload = focusV2DraftSavePayload($control, $cleaner, $apartment);
    $payload['setup']['comment'] = 'Instruction';
    $this->postJson(route('page-checks.control.focus-v2.draft'), $payload)->assertOk();
    $draft = ControlResponseDraft::query()->sole();
    $file = UploadedFile::fake()->image('instruction.jpg');
    $content = file_get_contents($file->getRealPath());
    $url = route('control-draft-recommendations.media.chunk', [$draft->id, (string) Str::uuid(), 0]);
    $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/octet-stream',
        'HTTP_X_UPLOAD_SIZE' => (string) strlen($content), 'HTTP_X_UPLOAD_NAME' => 'instruction.jpg'];
    $this->actingAs($cleaner)->call('PUT', $url, [], [], [], $headers, $content)->assertForbidden();
    $firstChunk = str_repeat('x', 512 * 1024);
    $largeHeaders = array_replace($headers, ['HTTP_X_UPLOAD_NAME' => 'instruction.mp4', 'HTTP_X_UPLOAD_SIZE' => (string) (256 * 1024 * 1024)]);
    $this->actingAs($supervisor)->call('PUT', $url, [], [], [], array_replace($largeHeaders, ['HTTP_X_UPLOAD_SIZE' => (string) (256 * 1024 * 1024 + 1)]), $firstChunk)->assertStatus(422);
    $this->actingAs($supervisor)->call('PUT', $url, [], [], [], $largeHeaders, $firstChunk)->assertOk()->assertJsonPath('complete', false);
    $this->actingAs($supervisor)->call('PUT', $url, [], [], [], $headers, $content)
        ->assertOk()->assertJsonPath('complete', true);
    $this->getJson(route('control-draft-recommendations.media.index', $draft))->assertJsonCount(1, 'media')->assertJsonPath('partial', false);
    $draftMedia = \App\Models\ControlDraftRecommendationMedia::query()->sole();
    $draftView = route('control-draft-recommendations.media.show', [$draft, $draftMedia]);
    $this->get($draftView.'?download=1')->assertDownload('instruction.jpg');
    $this->actingAs($cleaner)->get($draftView.'?download=1')->assertForbidden();
    $this->actingAs($supervisor);
    $final = focusV2FinalPayload($draft) + ['recommendations_deferred' => true];
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)->assertOk();
    $this->postJson(route('page-checks.control.focus-v2.submit'), $final)->assertJsonPath('replayed', true);
    $response = ControlResponse::query()->sole();
    expect(\App\Models\ControlDraftRecommendationMedia::query()->count())->toBe(0);
    $media = \App\Models\ControlRecommendationMedia::query()->sole();
    expect($media->published_at)->toBeNull()->and($response->comment)->toBe('');
    Storage::disk('local')->assertExists($media->path);
    $view = route('control-recommendations.media.show', [$response->id, $media->id]);
    $this->actingAs($cleaner)->get($view)->assertForbidden();
    $this->actingAs($supervisor)->postJson(route('control-recommendations.save', $response), ['body' => 'Instruction', 'publish' => true])->assertOk();
    $this->actingAs($cleaner)->get($view)->assertOk();
});
