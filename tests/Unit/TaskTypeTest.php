<?php

use App\Models\Task;

it('normalizes task types and preserves ordinary legacy tasks', function () {
    expect((new Task)->taskType())->toBe('general')
        ->and((new Task(['type' => 'cleaning']))->typeLabel())->toBe('Уборка')
        ->and((new Task(['type' => 'coaching']))->taskType())->toBe('coaching')
        ->and((new Task(['type' => 'shift_plan']))->taskType())->toBe('shift_plan')
        ->and((new Task(['type' => null]))->taskType())->toBe('general');
});
