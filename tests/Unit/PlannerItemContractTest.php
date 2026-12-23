<?php

use App\Services\Tasks\PlannerItemContract;

it('preserves the legacy item and distinguishes personal completion from a shared source', function () {
    $manual = ['id' => 3, 'kind' => 'general', 'done' => false, 'editable' => true,
        'completion_url' => '/complete', 'overdue' => true];
    $item = PlannerItemContract::attach($manual);
    expect(array_diff_key($item, ['planner' => true]))->toBe($manual)
        ->and($item['planner'])->toBe([
            'source' => 'task', 'completion_scope' => 'individual', 'completion_rule' => 'manual',
            'state' => 'active', 'visibility' => 'visible', 'overdue' => true,
            'can_complete_manually' => true, 'can_toggle_skip' => false,
        ]);

    $shared = PlannerItemContract::attach(['kind' => 'shift_plan', 'done' => true, 'daily_state' => 'completed']);
    expect($shared['planner']['completion_scope'])->toBe('shared')
        ->and($shared['planner']['completion_rule'])->toBe('source')
        ->and($shared['planner']['state'])->toBe('completed')
        ->and($shared['planner']['can_complete_manually'])->toBeFalse();
});

it('does not confuse personal hiding or expiration with completion', function () {
    $hidden = PlannerItemContract::attach(['kind' => 'shift_plan', 'done' => false,
        'daily_state' => 'skipped', 'archived' => true, 'skip_url' => '/skip']);
    expect($hidden['planner']['state'])->toBe('active')
        ->and($hidden['planner']['visibility'])->toBe('personally_hidden')
        ->and($hidden['planner']['can_toggle_skip'])->toBeTrue();

    $expired = PlannerItemContract::attach(['kind' => 'shift_plan', 'done' => false,
        'daily_state' => 'expired', 'archived' => true]);
    expect($expired['planner']['state'])->toBe('expired')
        ->and($expired['planner']['visibility'])->toBe('archived')
        ->and($expired['planner']['can_toggle_skip'])->toBeFalse();
});

it('keeps reports personal and does not allow manual completion of source-driven work', function () {
    $report = PlannerItemContract::attach(['kind' => 'shift_close', 'done' => false]);
    $recommendations = PlannerItemContract::attach(['kind' => 'control_recommendations', 'done' => false]);
    $onboarding = PlannerItemContract::attach(['kind' => 'onboarding', 'done' => false]);
    expect($report['planner']['completion_scope'])->toBe('individual')
        ->and($report['planner']['completion_rule'])->toBe('source')
        ->and($recommendations['planner']['completion_rule'])->toBe('all_pending')
        ->and($recommendations['planner']['can_complete_manually'])->toBeFalse()
        ->and($onboarding['planner']['completion_rule'])->toBe('source')
        ->and($onboarding['planner']['can_complete_manually'])->toBeFalse();
});

it('respects the existing manual action permission even for completed items that may be reopened', function () {
    $item = PlannerItemContract::attach(['kind' => 'general', 'done' => true, 'editable' => true, 'completion_url' => '/complete']);
    expect($item['planner']['state'])->toBe('completed')
        ->and($item['planner']['can_complete_manually'])->toBeTrue();
    $readonly = PlannerItemContract::attach(['kind' => 'general', 'done' => false, 'editable' => false, 'completion_url' => '/complete']);
    expect($readonly['planner']['can_complete_manually'])->toBeFalse();
});
