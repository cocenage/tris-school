<?php

use App\Services\Tasks\DailyFormTaskWindow;
use App\Services\Tasks\DailyTaskSettings;
use Carbon\CarbonImmutable;

it('uses one Rome-time window for both daily forms with stable target dates', function (): void {
    $day = '2026-12-14';
    $rome = fn (string $value) => CarbonImmutable::parse($value, 'Europe/Rome');
    $plan = DailyTaskSettings::PLAN;
    $close = DailyTaskSettings::CLOSE;
    expect(DailyFormTaskWindow::opensAt($plan, $day, '18:00')->toDateTimeString())->toBe('2026-12-13 18:00:00')
        ->and(DailyFormTaskWindow::opensAt($close, $day, '20:00')->toDateTimeString())->toBe('2026-12-14 20:00:00')
        ->and(DailyFormTaskWindow::subtitle($plan, $day, $rome('2026-12-13 18:00')))->toBe('На завтра')
        ->and(DailyFormTaskWindow::subtitle($plan, $day, $rome('2026-12-14 00:01')))->toBe('На сегодня')
        ->and(DailyFormTaskWindow::subtitle($close, $day, $rome('2026-12-14 20:00')))->toBe('За сегодня')
        ->and(DailyFormTaskWindow::subtitle($close, $day, $rome('2026-12-15 00:01')))->toBe('За вчера')
        ->and(DailyFormTaskWindow::state($plan, $day, $rome('2026-12-14 08:59:59'), false))->toBe('active')
        ->and(DailyFormTaskWindow::state($plan, $day, $rome('2026-12-14 09:00:00'), false))->toBe('expired')
        ->and(DailyFormTaskWindow::state($close, $day, $rome('2026-12-15 08:59:59'), false))->toBe('active')
        ->and(DailyFormTaskWindow::state($close, $day, $rome('2026-12-15 09:00:00'), false))->toBe('expired')
        ->and(DailyFormTaskWindow::state($plan, $day, $rome('2026-12-13 20:00'), false, true))->toBe('skipped')
        ->and(DailyFormTaskWindow::state($plan, $day, $rome('2026-12-14 10:00'), true, true))->toBe('completed');
});

it('preserves local 09:00 across the daylight saving transition', function (): void {
    $date = '2027-03-28';
    $end = DailyFormTaskWindow::expiresAt(DailyTaskSettings::PLAN, $date);
    expect($end->toDateTimeString())->toBe('2027-03-28 09:00:00')
        ->and($end->utc()->toDateTimeString())->toBe('2027-03-28 07:00:00');
});
