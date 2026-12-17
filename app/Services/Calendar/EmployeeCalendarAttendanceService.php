<?php

namespace App\Services\Calendar;

use App\Models\EmployeeCalendarAttendance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeCalendarAttendanceService
{
    private const TIMEZONE = 'Europe/Rome';

    public function __construct(private readonly EmployeeWorkCalendarService $calendar) {}

    public function forEmployee(User $employee, CarbonInterface $from, CarbonInterface $through): Collection
    {
        return EmployeeCalendarAttendance::query()
            ->where('user_id', $employee->id)
            ->whereBetween('attendance_date', [
                CarbonImmutable::parse($from)->toDateString(),
                CarbonImmutable::parse($through)->toDateString(),
            ])
            ->orderBy('marked_at')
            ->get()
            ->keyBy(fn (EmployeeCalendarAttendance $attendance): string => $attendance->attendance_date->toDateString());
    }

    public function markToday(User $employee, User $actor): EmployeeCalendarAttendance
    {
        abort_unless(
            $employee->is($actor)
                && in_array($employee->role, ['cleaner', 'supervisor'], true)
                && $employee->status === 'approved'
                && $employee->is_active,
            403,
        );

        return DB::transaction(function () use ($employee, $actor): EmployeeCalendarAttendance {
            $lockedEmployee = User::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $markedAt = CarbonImmutable::now(self::TIMEZONE);
            $date = $markedAt->toDateString();
            $existing = EmployeeCalendarAttendance::query()
                ->where('user_id', $lockedEmployee->id)
                ->whereDate('attendance_date', $date)
                ->first();

            if ($existing) {
                return $existing;
            }

            $day = $this->calendar->forEmployee($lockedEmployee, $markedAt, $markedAt)->get($date);

            if (($day['state'] ?? null) !== 'planned_work' || ($day['pending'] ?? false)) {
                throw ValidationException::withMessages([
                    'attendance' => 'Отметить приход можно только в подтверждённый рабочий день по графику.',
                ]);
            }

            DB::table('employee_calendar_attendances')->insertOrIgnore([
                'user_id' => $lockedEmployee->id,
                'attendance_date' => $date,
                'marked_at' => $markedAt->format('Y-m-d H:i:s'),
                'marked_by' => $actor->id,
                'marked_by_name_snapshot' => $actor->name,
                'created_at' => $markedAt->format('Y-m-d H:i:s'),
                'updated_at' => $markedAt->format('Y-m-d H:i:s'),
            ]);

            return EmployeeCalendarAttendance::query()
                ->where('user_id', $lockedEmployee->id)
                ->whereDate('attendance_date', $date)
                ->firstOrFail();
        });
    }
}
