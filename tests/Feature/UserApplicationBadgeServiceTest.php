<?php

use App\\Models\\DayOffRequest;
use App\\Models\\FeedbackSuggestion;
use App\\Models\\InventoryRequest;
use App\\Models\\SalaryQuestion;
use App\\Models\\ScheduleQuestion;
use App\\Models\\VacationRequest;
use App\\Services\\UserApplicationBadgeService;
use Illuminate\\Support\\Facades\\Schema;

it('does not crash when optional application tables are absent from a partial test schema', function (): void {
    foreach ([
        DayOffRequest::class,
        VacationRequest::class,
        InventoryRequest::class,
        SalaryQuestion::class,
        ScheduleQuestion::class,
        FeedbackSuggestion::class,
    ] as $model) {
        Schema::dropIfExists((new $model)->getTable());
    }

    expect(app(UserApplicationBadgeService::class)->count(1))->toBe(0);
});
