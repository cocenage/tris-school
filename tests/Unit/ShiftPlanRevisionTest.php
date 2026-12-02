<?php

use App\Models\ShiftPlan;
use App\Services\ShiftPlanService;

it('changes the revision when the published plan changes', function () {
    $plan = new ShiftPlan;
    $plan->forceFill([
        'id' => 1,
        'assignments' => [['user_id' => 2, 'activities' => ['schedule']]],
        'tasks' => [['task_id' => 3, 'title' => 'Проверить квартиру', 'time' => '10:00', 'assignees' => [2]]],
        'telegram_text' => 'План',
    ]);
    $before = ShiftPlanService::revision($plan);

    expect(ShiftPlanService::revision($plan))->toBe($before);
    $plan->assignments = [['user_id' => 2, 'activities' => ['schedule', 'control']]];
    expect(ShiftPlanService::revision($plan))->not->toBe($before);
});
