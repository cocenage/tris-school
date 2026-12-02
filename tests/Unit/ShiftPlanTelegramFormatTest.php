<?php

use App\Services\ShiftPlanService;

it('formats a shift plan as duties without task entries', function () {
    $text = ShiftPlanService::formatTelegram('2026-12-03', [
        ['name' => 'Сотрудник', 'activities' => ['coaching', 'control'], 'districts' => [], 'note' => 'Новые квартиры'],
        ['name' => 'Другой сотрудник', 'activities' => [], 'calendar_status' => 'off'],
    ]);

    expect($text)->toContain('Сотрудник — Коучинг + Контроль', 'Новые квартиры', 'Другой сотрудник — Выходной')
        ->not->toContain('План работы');
});
