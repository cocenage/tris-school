<?php

use App\Models\Apartment;
use App\Models\TelegramOperationalEvent;
use App\Models\TelegramOperationalObservation;
use App\Services\Telegram\TelegramDigestFormatter;
use App\Services\Telegram\TelegramEveningIntelligenceBuilder;
use App\Services\Telegram\TelegramOperationalEventObserver;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TelegramOperationalTestDatabase;

beforeEach(function () {
    config(['database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    TelegramOperationalTestDatabase::refresh();

    Schema::create('apartments', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
});

afterEach(function () {
    TelegramOperationalTestDatabase::purge();
    DB::purge('sqlite');
});

// The current district report consumes management_sections; the handoff consumes
// editorial_sections. Keep the evidence assertions on the real projection rather
// than expecting removed headings in the problems-only formatter.
function contributionEditorialLine(array $preview, string $section = 'attention'): array
{
    $items = collect($preview['editorial_sections'])->firstWhere('key', $section)['items'] ?? [];

    expect($items)->toHaveCount(1);

    return $items[0];
}

function contributionManagementText(array $preview): string
{
    return app(TelegramDigestFormatter::class)->eveningIntelligence($preview + [
        'linen_report' => ['cases' => [], 'incomplete' => false],
    ]);
}

it('reads only an explicitly saved no-cleanings choice for the reporting day', function () {
    Schema::create('telegram_scheduled_message_deliveries', function (Blueprint $table): void {
        $table->id();
        $table->string('control_type');
        $table->string('bot_type');
        $table->string('status');
        $table->dateTime('scheduled_for');
        $table->text('sequence_context');
    });
    $id = DB::table('telegram_scheduled_message_deliveries')->insertGetId([
        'control_type' => 'oks_shift_opening', 'bot_type' => 'work', 'status' => 'sent',
        'scheduled_for' => '2026-06-17 09:00:00',
        'sequence_context' => json_encode(['opening_draft' => ['como' => 0, 'lodi' => 1]]),
    ]);
    $method = new ReflectionMethod(TelegramEveningIntelligenceBuilder::class, 'cleaningPlan');
    $builder = app(TelegramEveningIntelligenceBuilder::class);
    $day = Carbon::parse('2026-06-17', 'Europe/Rome');
    expect($method->invoke($builder, $day, 'como'))->toBeNull();
    DB::table('telegram_scheduled_message_deliveries')->where('id', $id)->update([
        'sequence_context' => json_encode(['opening_quick' => true, 'opening_draft' => ['como' => 0, 'lodi' => 1]]),
    ]);
    expect($method->invoke($builder, $day, 'como'))->toBe('no_cleanings')
        ->and($method->invoke($builder, $day, 'lodi'))->toBeNull()
        ->and($method->invoke($builder, $day, 'navigli'))->toBeNull()
        ->and($method->invoke($builder, $day->copy()->addDay(), 'como'))->toBeNull();
});

it('keeps a named employees concrete action and its apartment traceable in the positive evening block', function () {
    $employeeId = DB::table('users')->insertGetId([
        'name' => 'Анна',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $apartment = Apartment::create(['name' => 'Via X']);
    $message = TelegramOperationalTestDatabase::message(
        'Я заметила дефект белья до заезда и сразу сообщила об этом.',
        messageId: '501',
    );
    $message->telegramUser->update(['linked_user_id' => $employeeId]);
    $message->topic->update(['apartment_id' => $apartment->id]);

    $result = app(TelegramOperationalEventObserver::class)->observe(
        $message->fresh(['chat', 'topic', 'telegramUser', 'attachments'])
    );
    $event = TelegramOperationalEvent::query()->firstOrFail();
    $evidence = $event->evidence()->with('observation.message.telegramUser')->firstOrFail();
    $preview = app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17');
    $positive = collect($preview['sections'])->firstWhere('key', 'positive')['items'][0];
    $text = contributionManagementText($preview);

    expect($result['event_types'])->toBe(['positive_contribution'])
        ->and($event->apartment_id)->toBe($apartment->id)
        ->and($event->confidence)->toBe('high')
        ->and($evidence->observation->message->id)->toBe($message->id)
        ->and($evidence->observation->message->telegramUser->linked_user_id)->toBe($employeeId)
        ->and($evidence->occurred_at)->not->toBeNull()
        ->and($positive['actor_user_id'])->toBe($employeeId)
        ->and($positive['actor_name'])->toBe('Анна')
        ->and($positive['context_label'])->toBe('Via X')
        ->and($positive['evidence'][0]['local_message_id'])->toBe($message->id)
        ->and($positive['evidence'][0]['telegram_message_id'])->toBe('501')
        ->and($text)->toContain('👏 Поводы для похвалы', 'Via X Анна', 'Я заметила дефект белья до заезда и сразу сообщила об этом.', '/501')
        ->not->toContain('Осталось на контроле:');
});

it('keeps a concrete contribution valid without apartment or inferred employee identity', function () {
    $reporterId = DB::table('users')->insertGetId([
        'name' => 'Мария',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $message = TelegramOperationalTestDatabase::message(
        'Анна помогла коллеге решить проблему с доступом.',
        messageId: '502',
    );
    $message->telegramUser->update(['linked_user_id' => $reporterId]);
    app(TelegramOperationalEventObserver::class)->observe($message);

    $preview = app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17');
    $positive = collect($preview['sections'])->firstWhere('key', 'positive')['items'][0];
    $text = contributionManagementText($preview);

    expect($positive['apartment_id'])->toBeNull()
        ->and($positive['actor_user_id'])->toBeNull()
        ->and($positive['context_label'])->toBeNull()
        ->and($text)->toContain('👏 Поводы для похвалы', '• Анна помогла коллеге решить проблему с доступом.', '/502')
        ->not->toContain('Via X');

});

it('includes a named colleague helping in the management praise section', function () {
    $message = TelegramOperationalTestDatabase::message('Анна помогла коллеге решить проблему с доступом.', messageId: '503');
    app(TelegramOperationalEventObserver::class)->observe($message);
    $preview = app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17');

    expect($preview['management_sections']['praise'])->toHaveCount(1)
        ->and($preview['management_sections']['praise'][0]['reported_text'])->toBe('Анна помогла коллеге решить проблему с доступом.');
});

it('does not merge positive evidence into a separate problem or praise routine work', function () {
    $observer = app(TelegramOperationalEventObserver::class);
    $observer->observe(TelegramOperationalTestDatabase::message(
        'Не работает ключ от квартиры.', messageId: '601',
    ));
    $message = TelegramOperationalTestDatabase::message(
        'Я помогла коллеге решить проблему с ключами.', messageId: '602',
    );
    $message->telegramUser->update(['linked_user_id' => DB::table('users')->insertGetId([
        'name' => 'Мария', 'created_at' => now(), 'updated_at' => now(),
    ])]);
    $positive = $observer->observe($message);
    $praise = $observer->observe(TelegramOperationalTestDatabase::message(
        'Анна молодец, спасибо!', messageId: '603',
    ));
    $routine = $observer->observe(TelegramOperationalTestDatabase::message(
        'Я убрала квартиру.', messageId: '604',
    ));

    $preview = app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17');
    $positiveItems = collect($preview['sections'])->firstWhere('key', 'positive')['items'];
    $text = contributionManagementText($preview);

    expect(TelegramOperationalEvent::query()->count())->toBe(2)
        ->and($positive['event_types'])->toBe(['positive_contribution'])
        ->and($positiveItems)->toHaveCount(1)
        ->and($praise['event_types'])->toBe([])
        ->and($routine['event_types'])->toBe([])
        ->and($text)->toContain('👏 Поводы для похвалы', 'Я помогла коллеге решить проблему с ключами.', '/602')
        ->not->toContain('Анна молодец, спасибо!', 'Я убрала квартиру.')
        ->and(substr_count($text, '👏 Поводы для похвалы'))->toBe(1)
        ->and(collect($preview['events'])->pluck('types')->flatten()->all())->toContain('problem');
});

it('omits the positive block when no concrete contribution was observed', function () {
    $observer = app(TelegramOperationalEventObserver::class);
    $observer->observe(TelegramOperationalTestDatabase::message(
        'Спасибо!', messageId: '701',
    ));
    $observer->observe(TelegramOperationalTestDatabase::message(
        'Не работает замок в квартире.', messageId: '702',
    ));

    $preview = app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17');
    $text = contributionManagementText($preview);

    expect($preview['management_sections']['praise'])->toBe([])
        ->and($text)->not->toContain('👏 Поводы для похвалы');
});

it('renders the normalized fact with the linked reporter and its supporting quote, but keeps actions unannotated', function () {
    $reporterId = DB::table('users')->insertGetId([
        'name' => 'Анна', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $message = TelegramOperationalTestDatabase::message(
        'В программе гостевого локера ошибка: код неправильный, правильный код 1291.', messageId: '801',
    );
    $message->telegramUser->update(['linked_user_id' => $reporterId]);
    app(TelegramOperationalEventObserver::class)->observe($message);

    $preview = app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17');
    $eventItem = collect($preview['events'])->first();
    $attention = contributionEditorialLine($preview);
    $actions = contributionEditorialLine($preview, 'actions');

    expect($eventItem['editorial'])
        ->toMatchArray([
            'relevant_today' => true,
            'state' => 'active',
            'needs_attention' => true,
            'next_action' => 'Исправить код гостевого локера в программе.',
        ])
        ->and($attention)->toMatchArray([
            'summary' => 'В программе указан неверный код гостевого локера; правильный код — 1291.',
            'author_name' => 'Анна',
            'quote' => 'В программе гостевого локера ошибка: код неправильный, правильный код 1291.',
        ])
        ->and($actions)->toMatchArray([
            'summary' => 'Исправить код гостевого локера в программе.', 'author_name' => null, 'quote' => null,
        ]);
});

it('quotes linked evidence without guessing an author from an unlinked Telegram profile', function () {
    $message = TelegramOperationalTestDatabase::message(
        'У вытяжки не работает свет.', messageId: '802',
    );
    app(TelegramOperationalEventObserver::class)->observe($message);

    $line = contributionEditorialLine(app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17'));

    expect($line)->toMatchArray(['summary' => 'У вытяжки не работает свет.', 'quote' => 'У вытяжки не работает свет.', 'author_name' => null]);
});

it('keeps the normalized summary but omits author and quote when the linked source has no usable text', function () {
    $reporterId = DB::table('users')->insertGetId([
        'name' => 'Мария', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $message = TelegramOperationalTestDatabase::message(
        'У вытяжки не работает свет.', messageId: '803',
    );
    $message->telegramUser->update(['linked_user_id' => $reporterId]);
    app(TelegramOperationalEventObserver::class)->observe($message);
    $message->update(['text' => null, 'caption' => null]);

    $line = contributionEditorialLine(app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17'));

    expect($line)->toMatchArray(['summary' => 'У вытяжки не работает свет.', 'author_name' => null, 'quote' => null]);
});

it('selects the most relevant root evidence instead of a newer unrelated event message', function () {
    $reporterId = DB::table('users')->insertGetId([
        'name' => 'Мария', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $newerAuthorId = DB::table('users')->insertGetId([
        'name' => 'Анна', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $root = TelegramOperationalTestDatabase::message(
        'В программе гостевого локера ошибка: код неправильный, правильный код 1291.', messageId: '804',
    );
    $root->telegramUser->update(['linked_user_id' => $reporterId]);
    app(TelegramOperationalEventObserver::class)->observe($root);
    $event = TelegramOperationalEvent::query()->firstOrFail();
    $newer = TelegramOperationalTestDatabase::message(
        'Спасибо, разобрались.', sentAt: '2026-06-17 08:10:00', messageId: '805', userId: '102',
    );
    $newer->telegramUser->update(['linked_user_id' => $newerAuthorId]);
    $observation = TelegramOperationalObservation::query()->create([
        'telegram_message_id' => $newer->id,
        'source_revision_hash' => hash('sha256', 'newer-unrelated-evidence'),
        'evaluation_kind' => 'message',
        'state' => 'completed',
        'outcome' => 'updated',
        'reason_code' => 'operational_problem',
        'confidence' => 'high',
        'is_current_revision' => true,
        'processed_at' => now(),
    ]);
    $event->evidence()->create([
        'observation_id' => $observation->id,
        'role' => 'report',
        'transition' => 'evidence',
        'status_before' => 'open',
        'status_after' => 'open',
        'confidence' => 'high',
        'occurred_at' => '2026-06-17 08:10:00',
        'is_current_revision' => true,
    ]);

    $line = contributionEditorialLine(app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17'));

    expect($line)->toMatchArray(['quote' => 'В программе гостевого локера ошибка: код неправильный, правильный код 1291.', 'author_name' => 'Мария']);
});

it('identifies the reporter without attributing a reported colleague action to them', function () {
    $reporterId = DB::table('users')->insertGetId([
        'name' => 'Мария', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $message = TelegramOperationalTestDatabase::message(
        'Анна помогла коллеге решить проблему с доступом.', messageId: '806',
    );
    $message->telegramUser->update(['linked_user_id' => $reporterId]);
    app(TelegramOperationalEventObserver::class)->observe($message);

    $line = contributionEditorialLine(app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17'), 'positive');

    expect($line)->toMatchArray(['author_name' => 'Мария', 'quote' => 'Анна помогла коллеге решить проблему с доступом.']);
});

it('renders the linked TRIS user for the exact evidence message selected as the quote', function () {
    $employeeId = DB::table('users')->insertGetId([
        'name' => 'Мария Иванова', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $message = TelegramOperationalTestDatabase::message('У вытяжки не работает свет.', messageId: '807');
    $message->telegramUser->update(['linked_user_id' => $employeeId]);
    app(TelegramOperationalEventObserver::class)->observe($message);

    $line = contributionEditorialLine(app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17'));

    expect($line)->toMatchArray(['summary' => 'У вытяжки не работает свет.', 'author_name' => 'Мария Иванова', 'quote' => 'У вытяжки не работает свет.']);
});

it('uses the existing Telegram ID account match read-only when linked_user_id is not populated', function () {
    DB::table('users')->insert([
        'name' => 'Елена', 'telegram_id' => '811', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $message = TelegramOperationalTestDatabase::message(
        'У вытяжки не работает свет.', messageId: '811', userId: '811',
    );
    app(TelegramOperationalEventObserver::class)->observe($message);

    $line = contributionEditorialLine(app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17'));

    expect($line)->toMatchArray(['author_name' => 'Елена', 'quote' => 'У вытяжки не работает свет.'])
        ->and($message->telegramUser->fresh()->linked_user_id)->toBeNull();
});

it('selects evidence about the same object and omits evidence about another object', function () {
    $employeeId = DB::table('users')->insertGetId([
        'name' => 'Мария', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $root = TelegramOperationalTestDatabase::message('Очки сломаны, выбрасывать?', messageId: '808');
    $root->telegramUser->update(['linked_user_id' => $employeeId]);
    app(TelegramOperationalEventObserver::class)->observe($root);
    $event = TelegramOperationalEvent::query()->firstOrFail();

    $unrelated = TelegramOperationalTestDatabase::message(
        'У тумбочки сломалась ножка.', sentAt: '2026-06-17 08:10:00', messageId: '809', userId: '102',
    );
    $observation = TelegramOperationalObservation::query()->create([
        'telegram_message_id' => $unrelated->id,
        'source_revision_hash' => hash('sha256', 'unrelated-object-evidence'),
        'evaluation_kind' => 'message',
        'state' => 'completed',
        'outcome' => 'updated',
        'reason_code' => 'operational_problem',
        'confidence' => 'high',
        'is_current_revision' => true,
        'processed_at' => now(),
    ]);
    $event->evidence()->create([
        'observation_id' => $observation->id,
        'role' => 'report',
        'transition' => 'evidence',
        'status_before' => 'open',
        'status_after' => 'open',
        'confidence' => 'high',
        'occurred_at' => '2026-06-17 08:10:00',
        'is_current_revision' => true,
    ]);

    $line = contributionEditorialLine(app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17'));

    expect($line)->toMatchArray(['quote' => 'Очки сломаны, выбрасывать?', 'author_name' => 'Мария']);
});

it('omits a quote when same-event evidence does not factually match the final summary', function () {
    $message = TelegramOperationalTestDatabase::message('У тумбочки сломалась ножка.', messageId: '810');
    app(TelegramOperationalEventObserver::class)->observe($message);
    TelegramOperationalEvent::query()->firstOrFail()->update([
        'summary' => 'Уточняли, что делать со сломанными очками.',
    ]);

    $preview = app(TelegramEveningIntelligenceBuilder::class)->build('2026-06-17');
    $items = collect($preview['editorial_sections'])->flatMap(fn ($section) => $section['items']);
    $matching = $items->filter(fn ($item) => str_contains(mb_strtolower($item['summary']), 'очк'));

    // The composer may omit an unsupported summary entirely, but it must never
    // cite the unrelated source as proof of that summary.
    expect($matching->pluck('quote')->filter()->all())->toBe([])
        ->and(TelegramOperationalEvent::query()->sole()->summary)->toContain('очк');
});
