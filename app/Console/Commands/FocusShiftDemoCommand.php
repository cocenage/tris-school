<?php

namespace App\Console\Commands;

use App\Models\CalendarEvent;
use App\Models\DayOffRequest;
use App\Models\User;
use App\Models\VacationRequest;
use App\Services\Calendar\EmployeeWorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FocusShiftDemoCommand extends Command
{
    protected $signature = 'tris:focus-shift-demo';
    protected $description = 'Seed a sample calendar shift only in the isolated mobile development database';

    public function handle(EmployeeWorkCalendarService $calendar): int
    {
        $path = config('database.connections.sqlite.database');
        $expected = realpath(storage_path('app/mobile-dev/primary.sqlite'));
        if (! app()->environment('mobiledev') || config('database.default') !== 'sqlite'
            || ! is_string($path) || ! $expected || realpath($path) !== $expected
            || config('database.connections.sqlite.url')) {
            $this->error('Refusing to write outside isolated mobiledev primary.sqlite.');
            return self::FAILURE;
        }
        foreach (['users', 'calendar_events', 'day_off_requests', 'day_off_request_days',
            'vacation_requests', 'vacation_request_days', 'employee_work_schedule_versions',
            'employee_calendar_adjustments'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error('Missing table: '.$table);
                return self::FAILURE;
            }
        }

        $start = CarbonImmutable::now('Europe/Rome')->startOfDay();
        $end = $start->addDays(6);
        $marker = 'FOCUS SHIFT DEMO '.$start->toDateString().': ';
        $staff = User::query()->activeStaff()->where('role', 'cleaner')->orderBy('id')->get();

        // Never create additional requests on rerun or overwrite existing requests.
        if (! CalendarEvent::query()->where('title', $marker.'Совещание')->exists()) {
            Model::withoutEvents(function () use ($calendar, $staff, $start, $end, $marker): void {
                DB::transaction(function () use ($calendar, $staff, $start, $end, $marker): void {
                    foreach ([
                        ['workflow', 'Совещание', 0, 0],
                        ['workflow', 'Обучение сотрудников', 2, 3],
                        ['holiday', 'День рождения (тест)', 0, 0],
                        ['peak', 'Повышенная нагрузка', 1, 3],
                        ['strike', 'Забастовка транспорта', 2, 2],
                        ['finance', 'Выплата зарплаты', 4, 4],
                    ] as [$type, $title, $first, $last]) {
                        CalendarEvent::query()->create([
                            'type' => $type, 'title' => $marker.$title,
                            'description' => 'Демонстрационное событие',
                            'start_date' => $start->addDays($first)->toDateString(),
                            'end_date' => $start->addDays($last)->toDateString(),
                            'repeat_type' => 'none', 'is_active' => true, 'priority' => 80,
                        ]);
                    }

                    $projection = $calendar->forEmployees($staff, $start, $end);
                    $vacationDates = collect(range(0, 3))->map(fn ($offset) => $start->addDays($offset)->toDateString());
                    $employee = $staff->first(function ($person) use ($projection, $vacationDates) {
                        $days = $projection->get($person->id, collect());
                        return $vacationDates->every(function ($date) use ($days) {
                            $day = $days->get($date);
                            return in_array($day['state'] ?? null, ['planned_work', 'regular_day_off'], true)
                                && empty($day['sources']);
                        });
                    });
                    if ($employee) {
                        $request = VacationRequest::query()->create([
                            'user_id' => $employee->id, 'start_date' => $vacationDates->first(),
                            'end_date' => $vacationDates->last(), 'days_count' => $vacationDates->count(),
                            'status' => 'approved', 'reason' => $marker.'Поездка к семье',
                            'reviewed_at' => now(), 'notified_at' => now(),
                        ]);
                        foreach ($vacationDates as $date) {
                            $request->days()->create(['user_id' => $employee->id, 'date' => $date,
                                'status' => 'approved', 'reviewed_at' => now()]);
                        }
                    }

                    // Reduce actual planned headcount on two dates, leaving existing
                    // requests and unknown schedules untouched.
                    $projection = $calendar->forEmployees($staff, $start, $end);
                    foreach ([1 => .70, 2 => .45] as $offset => $target) {
                        $date = $start->addDays($offset)->toDateString();
                        $eligible = $staff->filter(fn ($person) =>
                            ($projection->get($person->id)?->get($date)['state'] ?? null) !== 'not_employed');
                        $working = $eligible->filter(fn ($person) =>
                            ($projection->get($person->id)?->get($date)['state'] ?? null) === 'planned_work');
                        $take = max(0, $working->count() - (int) floor($eligible->count() * $target));
                        $available = $working->filter(fn ($person) => empty($projection->get($person->id)?->get($date)['sources']));
                        foreach ($available->take($take) as $person) {
                            $request = DayOffRequest::query()->create([
                                'user_id' => $person->id, 'status' => 'approved',
                                'reason' => $marker.'Личные обстоятельства',
                                'submitted_at' => now(), 'reviewed_at' => now(), 'notified_at' => now(),
                            ]);
                            $request->days()->create(['user_id' => $person->id, 'date' => $date,
                                'status' => 'approved', 'reviewed_at' => now()]);
                        }
                    }
                });
            });
        }

        $projection = $calendar->forEmployees($staff, $start, $end);
        $rows = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $key = $day->toDateString();
            $states = $projection->map(fn ($days) => $days->get($key)['state'] ?? 'unknown_schedule')
                ->reject(fn ($state) => $state === 'not_employed');
            $rows[] = [$key, $states->filter(fn ($state) => $state === 'planned_work')->count(),
                $states->count(), $states->filter(fn ($state) => $state === 'unknown_schedule')->count()];
        }
        $this->table(['Date', 'Planned', 'Total', 'Unknown'], $rows);
        $this->info('Demo events are ready. Actual shift colours depend on known employee schedules.');
        return self::SUCCESS;
    }
}
