<?php

namespace App\Console\Commands;

use App\Models\DayOffRequest;
use App\Models\User;
use App\Models\VacationRequest;
use App\Services\Calendar\EmployeeWorkCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class FocusStaffDemoCommand extends Command
{
    protected $signature = 'tris:focus-staff-demo';
    protected $description = 'Create synthetic staff with known weekly schedules and sample absences in mobiledev';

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
        $actual = collect(DB::select('PRAGMA database_list'))->firstWhere('name', 'main');
        if (! $actual || realpath($actual->file) !== $expected) {
            $this->error('Unexpected actual database file.');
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

        $today = CarbonImmutable::now('Europe/Rome')->startOfDay();
        $marker = 'FOCUS STAFF DEMO '.$today->toDateString().': ';
        $staff = Model::withoutEvents(fn () => DB::transaction(function () use ($today, $marker, $calendar) {
            $names = ['Анна', 'Мария', 'Елена', 'Виктория', 'Ольга', 'Ирина', 'Светлана', 'Наталья', 'Дарья', 'Юлия', 'Кристина', 'Алина'];
            $people = collect();
            foreach ([...$names, 'София', 'Полина', 'Александра'] as $i => $name) {
                $role = $i < count($names) ? 'cleaner' : 'supervisor';
                $email = sprintf('focus-staff-demo-%02d@example.invalid', $i + 1);
                $days = [$i % 7 + 1, ($i + 3) % 7 + 1];
                $person = User::query()->firstOrCreate(['email' => $email], [
                    'name' => $name.' · DEMO', 'role' => $role, 'status' => 'approved',
                    'is_active' => true, 'password' => Str::random(48),
                    'work_started_at' => $today->subMonths(5)->toDateString(),
                    'weekend_days' => $days,
                ]);
                $people->push($person);
            }

            // Complete the known fixture identities from previous mobile demos,
            // without altering real employees or existing schedule-version history.
            $legacy = User::query()->activeStaff()->whereIn('email', [
                'apartment-demo-anna@example.invalid', 'apartment-demo-maria@example.invalid',
                'apartment-demo-elena@example.invalid', 'apartment-demo-sofia@example.invalid',
                'mobile-preview-cleaner@example.invalid', 'mobile-preview-supervisor@example.invalid',
            ])->get();
            foreach ($legacy as $i => $person) {
                if ($person->workScheduleVersions()->exists()) {
                    continue;
                }
                $changes = [];
                if (! $person->work_started_at) {
                    $changes['work_started_at'] = $today->subMonths(5)->toDateString();
                }
                if (! is_array($person->weekend_days)) {
                    $changes['weekend_days'] = [$i % 7 + 1, ($i + 3) % 7 + 1];
                }
                if ($changes !== []) {
                    $person->fill($changes)->save();
                }
            }

            $end = $today->addDays(6);
            $projection = $calendar->forEmployees($people, $today, $end);
            if (! VacationRequest::query()->where('reason', $marker.'Поездка к семье')->exists()) {
                $dates = collect(range(0, 3))->map(fn ($offset) => $today->addDays($offset)->toDateString());
                $person = $people->first(fn ($person) => $person->role === 'cleaner' &&
                    $dates->every(fn ($date) => empty($projection->get($person->id)?->get($date)['sources'])));
                if ($person) {
                    $request = VacationRequest::create([
                        'user_id' => $person->id, 'start_date' => $dates->first(), 'end_date' => $dates->last(),
                        'days_count' => $dates->count(), 'status' => 'approved',
                        'reason' => $marker.'Поездка к семье', 'reviewed_at' => now(), 'notified_at' => now(),
                    ]);
                    foreach ($dates as $date) {
                        $request->days()->create(['user_id' => $person->id, 'date' => $date,
                            'status' => 'approved', 'reviewed_at' => now()]);
                    }
                }
            }

            $projection = $calendar->forEmployees($people, $today, $end);
            foreach ([1 => 2, 2 => 5] as $offset => $count) {
                $date = $today->addDays($offset)->toDateString();
                $reason = $marker.'Личные обстоятельства '.$date;
                if (DayOffRequest::query()->where('reason', $reason)->exists()) {
                    continue;
                }
                $eligible = $people->filter(function ($person) use ($projection, $date) {
                    $day = $projection->get($person->id)?->get($date);
                    return $person->role === 'cleaner' && ($day['state'] ?? null) === 'planned_work' && empty($day['sources']);
                })->take($count);
                foreach ($eligible as $person) {
                    $request = DayOffRequest::create([
                        'user_id' => $person->id, 'status' => 'approved', 'reason' => $reason,
                        'submitted_at' => now(), 'reviewed_at' => now(), 'notified_at' => now(),
                    ]);
                    $request->days()->create(['user_id' => $person->id, 'date' => $date, 'status' => 'approved', 'reviewed_at' => now()]);
                }
            }
            return $people;
        }));

        $this->table(['ID', 'Name', 'Role', 'Weekend (ISO)'], $staff->map(fn ($person) => [
            $person->id, $person->name, $person->role, implode(', ', $person->weekend_days ?? []),
        ])->all());

        $all = User::query()->activeStaff()->whereIn('role', ['cleaner', 'supervisor'])->get();
        $projection = $calendar->forEmployees($all, $today, $today->addDays(6));
        $rows = [];
        for ($date = $today; $date->lte($today->addDays(6)); $date = $date->addDay()) {
            $key = $date->toDateString();
            $row = [$key];
            foreach (['cleaner', 'supervisor'] as $role) {
                $states = $all->where('role', $role)->map(fn ($person) =>
                    $projection->get($person->id)?->get($key)['state'] ?? 'unknown_schedule')
                    ->reject(fn ($state) => $state === 'not_employed');
                $row[] = $states->filter(fn ($state) => $state === 'planned_work')->count().'/'.$states->count();
                $row[] = $states->filter(fn ($state) => $state === 'unknown_schedule')->count();
            }
            $rows[] = $row;
        }
        $this->table(['Date', 'Cleaners working', 'Unknown', 'Supervisors working', 'Unknown'], $rows);
        $this->info('Synthetic staff ready. Real staff schedules were not changed.');
        return self::SUCCESS;
    }
}
