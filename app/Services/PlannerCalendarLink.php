<?php

namespace App\Services;

final class PlannerCalendarLink
{
    /** Open the shared mobile planner without removing non-shell compatibility. */
    public static function forDay(?int $employee = null, ?string $day = null): string
    {
        if (MobilePreview::usesShell(request()) && ! app(RolePreviewContext::class)->isActive()) {
            return route('page-home', array_filter([
                'planner' => 'calendar', 'employee' => $employee, 'day' => $day,
            ], fn ($value) => $value !== null));
        }

        $params = $day ? ['month' => substr($day, 0, 7), 'day' => $day] : [];

        return $employee === null
            ? route('page-profile.calendar', $params)
            : route('employees.calendar', ['employee' => $employee] + $params);
    }
}
