<?php

namespace App\Services\Calendar;

use App\Models\User;
use Carbon\CarbonImmutable;

class EmployeeCalendarConflictService
{
    public function __construct(private EmployeeWorkCalendarService $calendar) {}

    /**
     * A vacation may span regular days off; an individual day-off request may not.
     * Ignore the pending row being reviewed, but not other active requests.
     */
    public function reason(User $employee, string $date, string $kind, ?int $reviewingDayId = null): ?string
    {
        $day = CarbonImmutable::parse($date, 'Europe/Rome')->startOfDay();
        $projection = $this->calendar->forEmployee($employee, $day, $day)->first();
        if (! $projection) {
            return 'Не удалось определить график сотрудника.';
        }

        foreach ($projection['sources'] ?? [] as $source) {
            if (! in_array($source['type'] ?? null, ['day_off', 'vacation'], true)
                || ($source['superseded'] ?? false)) {
                continue;
            }
            if ($reviewingDayId !== null && $source['type'] === $kind
                && (int) ($source['request_day_id'] ?? 0) === $reviewingDayId) {
                continue;
            }
            if (in_array($source['status'] ?? null, ['pending', 'approved'], true)) {
                return 'На эту дату уже есть действующая заявка.';
            }
        }

        return match ($projection['state']) {
            'planned_work' => null,
            'regular_day_off' => $kind === 'vacation' ? null : 'В этот день у вас уже выходной.',
            'approved_absence' => 'На эту дату уже согласовано отсутствие.',
            'no_work' => 'На эту дату работа не назначена.',
            'not_employed' => 'Дата вне периода работы сотрудника.',
            default => 'График на эту дату не подтверждён.',
        };
    }
}
