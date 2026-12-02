<?php

namespace App\Services;

use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class StaffDirectory
{
    public function query(User $actor): Builder
    {
        abort_unless($actor->is_active && $actor->canViewAllStaffActivity() && ! app(RolePreviewContext::class)->isActive(), 403);

        return User::query()->activeStaff()->whereIn('role', $actor->isAdmin()
            ? ['cleaner', 'supervisor', 'admin']
            : ['cleaner', 'supervisor']);
    }

    public static function roleLabel(string $role): string
    {
        return match ($role) {
            'cleaner' => 'Клинер',
            'supervisor' => 'Супервайзер',
            'admin' => 'Администратор',
            default => 'Сотрудник',
        };
    }

    public static function city(User $employee): string
    {
        // Registration stores a city, not a verified operational district.
        $city = data_get($employee->registration_data, 'city');

        return is_string($city) ? trim($city) : '';
    }

    // Self-declared location; not an operational assignment or permission.
    public static function district(User $employee): string
    {
        $district = data_get($employee->registration_data, 'district');

        return is_string($district) ? trim($district) : '';
    }

    public function todayStatuses(iterable $employees): Collection
    {
        $staff = collect($employees)->filter(fn (User $employee) => in_array($employee->role, ['cleaner', 'supervisor'], true));
        if ($staff->isEmpty()) {
            return collect();
        }

        $tables = Schema::getTableListing(schemaQualified: false);
        if (array_diff(['employee_work_schedule_versions', 'employee_calendar_adjustments', 'day_off_requests', 'day_off_request_days', 'vacation_requests', 'vacation_request_days'], $tables)) {
            return collect();
        }

        $today = CarbonImmutable::now('Europe/Rome')->startOfDay();

        return app(EmployeeWorkCalendarService::class)->forEmployees($staff, $today, $today)
            ->map(fn (Collection $days) => self::statusForDay($days->get($today->toDateString(), [])));
    }

    public static function statusForDay(array $day): string
    {
        return match ($day['state'] ?? null) {
            'planned_work' => 'work',
            'regular_day_off' => 'off',
            'approved_absence' => self::absenceStatus($day['sources'] ?? []),
            'no_work' => 'no_work',
            default => 'unknown',
        };
    }

    private static function absenceStatus(array $sources): string
    {
        $active = collect($sources)->reject(fn (array $source) => ($source['superseded'] ?? false) || ($source['is_reversal'] ?? false));
        $manual = $active->last(fn (array $source) => ($source['type'] ?? null) === 'manual_adjustment');
        if ($manual !== null) {
            return match ($manual['category'] ?? null) {
                'vacation', 'unpaid_leave' => 'vacation',
                'day_off' => 'off',
                default => 'absence',
            };
        }

        $approved = $active->filter(fn (array $source) => ($source['status'] ?? null) === 'approved');
        if ($approved->contains(fn (array $source) => ($source['type'] ?? null) === 'vacation')) {
            return 'vacation';
        }
        if ($approved->contains(fn (array $source) => ($source['type'] ?? null) === 'day_off')) {
            return 'off';
        }

        return 'absence';
    }

    public static function matchesTodayFilter(string $status, string $filter): bool
    {
        return match ($filter) {
            'work' => $status === 'work',
            'off' => in_array($status, ['off', 'vacation', 'absence', 'no_work'], true),
            'unknown' => $status === 'unknown',
            default => true,
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'work' => 'Рабочий день по графику',
            'off' => 'Выходной',
            'vacation' => 'Отпуск',
            'absence' => 'Одобрено отсутствие',
            'no_work' => 'Работа не назначена',
            default => 'График не зафиксирован',
        };
    }
}
