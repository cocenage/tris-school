<?php

uses(Tests\TestCase::class);

use App\Services\ShiftPlanService;
use App\Services\ShiftCloseService;
use App\Services\Telegram\DailyFormTelegram;

it('formats a tagged duty schedule using real usernames and explicit zones', function () {
    $text = ShiftPlanService::formatTelegram('2026-12-08', [
        ['name' => 'Supervisor', 'telegram_username' => '@example_user', 'activities' => ['admin', 'duty'], 'districts' => ['lambrate', 'lodi']],
        ['name' => 'Another employee', 'telegram_username' => null, 'activities' => [], 'calendar_status' => 'off', 'note' => 'Болеет'],
    ]);
    expect($text)->toBe("08.12.26 вторник\n\n@example_user — Дежурство Lambrate + Lodi + админ в этих зонах\n\nAnother employee — Выходной\nБолеет");
    expect(DailyFormTelegram::person('Fallback', 'invalid username'))->toBe('Fallback');
});

it('preserves long report text including unicode and blank lines', function () {
    $text = str_repeat("Строка & <текст> 😀\n\n", 800);
    $chunks = DailyFormTelegram::chunks($text);
    expect(count($chunks))->toBeGreaterThan(1)
        ->and(implode('', $chunks))->toBe($text);
    foreach ($chunks as $chunk) {
        expect(strlen(mb_convert_encoding($chunk, 'UTF-16LE', 'UTF-8')) / 2)->toBeLessThanOrEqual(3500);
    }
});

it('includes the individual report author but hides the covered roster', function () {
    $text = ShiftCloseService::formatTelegram('2026-12-08', '@example_user', ['Lambrate'],
        ['extra' => 'none'], [], [['name' => '@another_user']]);
    expect($text)->toContain('08.12.26 вторник', '@example_user', 'Lambrate', 'EXTRA TIME: Не было')->not->toContain('Сотрудники:', '@another_user');
});

it('starts Telegram messages with the form date only, not a title', function () {
    $today = \Carbon\CarbonImmutable::parse('2026-12-09 20:00', 'Europe/Rome');
    $schedule = ShiftPlanService::formatTelegram($today->addDay()->toDateString(), []);
    $report = ShiftCloseService::formatTelegram(ShiftCloseService::workDate($today), '@example_user', [], [], []);
    expect(DailyFormTelegram::messageBody($schedule))->toBe('<b>10.12.26 четверг</b>')
        ->and(DailyFormTelegram::messageBody($report))->toStartWith("<b>09.12.26 среда</b>\n\n@example_user")
        ->not->toContain('Итоги дня', 'График дежурств')
        ->and(DailyFormTelegram::messageBody('<test>', 1))->toBe('&lt;test&gt;');
});
