<?php

use App\Services\Tasks\TaskRecurrenceService;
use Carbon\CarbonImmutable;

it('matches weekdays, anchor weekdays and custom ISO weekdays', function () {
    $anchor = CarbonImmutable::parse('2026-12-28', 'Europe/Rome');
    $matches = fn ($rule, $days, $offset) => TaskRecurrenceService::matches($rule, $days, $anchor, $anchor->addDays($offset));

    expect($matches('daily', [], -1))->toBeFalse()
        ->and($matches('daily', [], 5))->toBeTrue()
        ->and($matches('weekdays', [], 5))->toBeFalse()
        ->and($matches('weekdays', [], 7))->toBeTrue()
        ->and($matches('weekly', [], 7))->toBeTrue()
        ->and($matches('weekly', [], 1))->toBeFalse()
        ->and($matches('custom', ['2', '4'], 1))->toBeTrue()
        ->and($matches('custom', [2, 4], 2))->toBeFalse();
});
