<?php

use App\Services\Telegram\TelegramScheduledControlSummaryBuilder;
use App\Services\Telegram\TelegramWeeklyOperationalReportBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

function weeklyOperationalSummaryFixture(): array
{
    $timeline = static fn (string $status, string $at, string $text, string $messageId, bool $repeat = false): array => [
        'status' => $status,
        'responded_at' => $at,
        'source_message_id' => $messageId,
        'source_url' => 'https://t.me/c/100123/'.$messageId,
        'text' => $text,
        'author_name' => 'Сотрудник',
        'reason' => $status === 'problem' ? 'Опоздание' : null,
        'is_repeat_check' => $repeat,
    ];

    return [
        'totals' => ['sent' => 2, 'responded' => 2, 'districts_without_answer' => 1],
        'deliveries' => [
            [
                'delivery_id' => 21, 'trigger_delivery_id' => null, 'control_type' => 'first_cleanings_started',
                'delivery_status' => 'sent', 'eligible_for_statistics' => true, 'response_count' => 1,
                'source_url' => 'https://t.me/c/100123/200',
                'district_history' => [[
                    'district' => 'Lambrate', 'district_key' => 'lambrate', 'status' => 'problem', 'resolved_at' => '2026-11-09T13:10:00+01:00',
                    'timeline' => [$timeline('problem', '2026-11-09T12:01:00+01:00', 'Уборка задерживается', '201')],
                ]],
                'interpreted_responses' => [],
            ],
            [
                'delivery_id' => 22, 'trigger_delivery_id' => 21, 'control_type' => 'first_cleanings_finishing',
                'delivery_status' => 'sent', 'eligible_for_statistics' => true, 'response_count' => 1,
                'district_history' => [[
                    'district' => 'Lambrate', 'district_key' => 'lambrate', 'status' => 'confirmed', 'resolved_at' => null,
                    'timeline' => [$timeline('confirmed', '2026-11-09T13:10:00+01:00', 'Завершили', '202', true)],
                ]],
                'interpreted_responses' => [],
            ],
        ],
        'missing_deliveries' => [],
    ];
}

it('builds a Rome Monday-to-Sunday summary and counts linked repeat problems once', function (): void {
    $source = weeklyOperationalSummaryFixture();
    $builder = Mockery::mock(TelegramScheduledControlSummaryBuilder::class);
    $builder->shouldReceive('day')->once()->with('2026-11-10')->andReturn(CarbonImmutable::parse('2026-11-10', 'Europe/Rome'));
    $builder->shouldReceive('build')->once()->with('2026-11-09', null, null, null, '2026-11-15')->andReturn($source);
    $builder->shouldReceive('build')->once()->with('2026-11-02', null, null, null, '2026-11-08')->andReturn($source);
    app()->instance(TelegramScheduledControlSummaryBuilder::class, $builder);

    $summary = app(TelegramWeeklyOperationalReportBuilder::class)->build('2026-11-10');

    expect($summary['period'])->toMatchArray(['start' => '2026-11-09', 'end' => '2026-11-15', 'timezone' => 'Europe/Rome'])
        ->and($summary['totals']['sent_controls'])->toBe(2)
        ->and($summary['totals']['completed_controls'])->toBe(2)
        ->and($summary['totals']['problems_found'])->toBe(1)
        ->and($summary['totals']['problems_resolved'])->toBe(1)
        ->and($summary['totals']['problems_open'])->toBe(0)
        ->and($summary['districts'])->toHaveCount(5)
        ->and($summary['issues'][0]['timeline'])->toHaveCount(2)
        ->and($summary['issues'][0]['repeat_count'])->toBe(1)
        ->and($summary['issues'][0]['reason'])->toBe('Опоздание');
});

it('renders a read-only week preview without sending Telegram requests', function (): void {
    $source = weeklyOperationalSummaryFixture();
    $builder = Mockery::mock(TelegramScheduledControlSummaryBuilder::class);
    $builder->shouldReceive('day')->once()->with('2026-11-10')->andReturn(CarbonImmutable::parse('2026-11-10', 'Europe/Rome'));
    $builder->shouldReceive('build')->twice()->andReturn($source);
    app()->instance(TelegramScheduledControlSummaryBuilder::class, $builder);
    Http::fake();

    expect(Artisan::call('telegram:weekly-operational-report-preview', ['--week' => '2026-11-10']))->toBe(0)
        ->and(Artisan::output())->toContain('09.11.2026–15.11.2026', 'Lambrate', 'Опоздание', 'Количество проблем с повторными проверками: 1.')
        ->and(Http::recorded())->toBeEmpty();
});

it('does not turn missing periods into zeroes and keeps weekly sending disabled by default', function (): void {
    $empty = ['totals' => [], 'deliveries' => [], 'missing_deliveries' => []];
    $builder = Mockery::mock(TelegramScheduledControlSummaryBuilder::class);
    $builder->shouldReceive('day')->once()->with('2026-11-03')->andReturn(CarbonImmutable::parse('2026-11-03', 'Europe/Rome'));
    $builder->shouldReceive('build')->twice()->andReturn($empty);
    app()->instance(TelegramScheduledControlSummaryBuilder::class, $builder);
    Http::fake();

    $summary = app(TelegramWeeklyOperationalReportBuilder::class)->build('2026-11-03');
    config(['services.telegram.weekly_operational_report_enabled' => false]);
    $sendStatus = Artisan::call('telegram:weekly-operational-report-send', ['--week' => '2026-11-03', '--chat-id' => '-100123']);

    expect($summary['has_data'])->toBeFalse()
        ->and($summary['totals'])->toBeNull()
        ->and($summary['comparison']['unavailable'])->toContain('Нет данных')
        ->and($sendStatus)->toBe(0)
        ->and(Artisan::output())->toContain('"skipped":"disabled"')
        ->and(Http::recorded())->toBeEmpty();
});
