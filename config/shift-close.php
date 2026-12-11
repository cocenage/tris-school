<?php

return [
    // Explicit, independent supervisor assignments. Do not infer them from names.
    'assignee_ids' => array_values(array_filter(array_map('intval', explode(',', env('SHIFT_CLOSE_ASSIGNEE_IDS', ''))))),
    'thanks_url' => env('SHIFT_CLOSE_THANKS_URL'),
    // Optional HH:MM Rome time; without a configured time, the task stays last in the list.
    'start_time' => env('SHIFT_CLOSE_START_TIME'),
    // Reports completed shortly after midnight still belong to the previous shift.
    'day_boundary_hour' => (int) env('SHIFT_CLOSE_DAY_BOUNDARY_HOUR', 4),
];
