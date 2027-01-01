<?php

namespace App\Services\Tasks;

/**
 * Add a common read contract to an already authorized planner item.
 *
 * The source remains authoritative for completion, assignment and access.
 * Legacy fields are retained for existing web and mobile clients.
 */
final class PlannerItemContract
{
    public static function attach(array $item): array
    {
        [$source, $scope, $rule] = match ($item['kind']) {
            DailyTaskSettings::PLAN => ['shift_plan', 'shared', 'source'],
            DailyTaskSettings::CLOSE => ['shift_close', 'individual', 'source'],
            'control_recommendations' => ['control_recommendations', 'individual', 'all_pending'],
            'tea' => ['tea', 'individual', empty($item['completion_url']) ? 'source' : 'manual'],
            'request_workflow' => ['request_workflow', !empty($item['group_task']) ? 'shared' : 'individual', 'source'],
            'onboarding' => ['task', 'individual', 'source'],
            default => ['task', 'individual', 'manual'],
        };

        $dailyState = $item['daily_state'] ?? null;
        $state = match (true) {
            (bool) ($item['done'] ?? false) => 'completed',
            $dailyState === 'expired' => 'expired',
            default => 'active',
        };
        $visibility = match (true) {
            $state === 'active' && $dailyState === 'skipped' => 'personally_hidden',
            $state === 'expired' => 'archived',
            default => 'visible',
        };

        $item['planner'] = [
            'source' => $source,
            'completion_scope' => $scope,
            'completion_rule' => $rule,
            'state' => $state,
            'visibility' => $visibility,
            'overdue' => (bool) ($item['overdue'] ?? false),
            'can_complete_manually' => $rule === 'manual'
                && (bool) ($item['editable'] ?? false)
                && filled($item['completion_url'] ?? null),
            'can_toggle_skip' => filled($item['skip_url'] ?? null),
        ];

        return $item;
    }
}
