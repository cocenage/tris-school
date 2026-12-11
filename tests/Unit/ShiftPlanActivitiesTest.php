<?php

use App\Services\ShiftPlanService;

it('combines shift activities without changing historical assignments', function () {
    expect(ShiftPlanService::assignmentTitle(['duty' => 'control']))->toBe('В графике + Контроль')
        ->and(ShiftPlanService::assignmentTitle(['activities' => ['coaching', 'control']]))->toBe('Коучинг + Контроль')
        ->and(ShiftPlanService::assignmentTitle(['activities' => ['duty', 'admin']]))->toBe('Дежурство + Админ')
        ->and(ShiftPlanService::assignmentTitle(['activities' => ['office']]))->toBe('Работа в офисе')
        ->and(ShiftPlanService::assignmentTitle(['duty' => 'office']))->toBe('Работа в офисе')
        ->and(ShiftPlanService::assignmentTitle(['activities' => [], 'calendar_status' => 'vacation']))->toBe('Отпуск')
        ->and(ShiftPlanService::assignmentTitle(['activities' => [], 'calendar_status' => 'unknown']))->toBe('График не зафиксирован');
});

it('publishes office work as a status without creating an actionable task', function () {
    $text = ShiftPlanService::formatTelegram('2026-12-11', [[
        'name' => 'Supervisor',
        'activities' => ['office'],
    ]]);

    expect($text)->toContain('Supervisor — Работа в офисе')
        ->and(\App\Services\Tasks\ShiftPlanWork::activityRows([[
            'user_id' => 17,
            'activities' => ['office'],
            'districts' => [],
        ]]))->toBe([]);
});
