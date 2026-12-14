<?php

use App\Console\Commands\SendTomorrowCalendarEventsNotification;
use App\Models\User;
use App\Services\Calendar\CalendarSummaryService;
use App\Services\Calendar\EmployeeWorkCalendarService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'Europe/Rome'));

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->date('work_started_at')->nullable();
        $table->json('weekend_days')->nullable();
        $table->timestamps();
    });

    DB::table('users')->insert([
        'id' => 21,
        'name' => 'Сотрудник с известным графиком на дату запуска',
        'role' => 'cleaner',
        'status' => 'approved',
        'is_active' => true,
        'work_started_at' => '2020-04-15',
        'weekend_days' => json_encode([7]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ([
        '2026_11_04_160000_create_employee_work_schedule_versions_table.php',
        '2026_11_04_160001_create_employee_calendar_adjustments_table.php',
        '2026_11_04_160002_create_user_calendar_permissions_table.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }

    Schema::create('day_off_requests', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id');
        $table->string('status');
        $table->text('reason')->nullable();
        $table->timestamps();
    });

    Schema::create('day_off_request_days', function (Blueprint $table) {
        $table->id();
        $table->foreignId('day_off_request_id');
        $table->foreignId('user_id');
        $table->date('date');
        $table->string('status');
        $table->text('admin_comment')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->foreignId('reviewed_by')->nullable();
        $table->timestamps();
    });

    Schema::create('vacation_requests', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id');
        $table->date('start_date')->nullable();
        $table->date('end_date')->nullable();
        $table->unsignedInteger('days_count')->nullable();
        $table->string('status');
        $table->text('reason')->nullable();
        $table->timestamps();
    });

    Schema::create('vacation_request_days', function (Blueprint $table) {
        $table->id();
        $table->foreignId('vacation_request_id');
        $table->foreignId('user_id');
        $table->date('date');
        $table->string('status');
        $table->text('admin_comment')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->foreignId('reviewed_by')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    // Adjustments can refer to earlier adjustments; empty the self-referencing table
    // before tearing down the fixture.
    if (Schema::hasTable('employee_calendar_adjustments')) {
        Schema::withoutForeignKeyConstraints(fn () => DB::table('employee_calendar_adjustments')->delete());
    }
    foreach ([
        'vacation_request_days',
        'vacation_requests',
        'day_off_request_days',
        'day_off_requests',
        'user_calendar_permissions',
        'employee_calendar_adjustments',
        'employee_work_schedule_versions',
        'users',
    ] as $table) {
        Schema::dropIfExists($table);
    }

    Carbon::setTestNow();
});

it('uses the initial schedule back to employment even when the current profile has changed', function () {
    $employee = User::findOrFail(21);
    $employee->forceFill(['weekend_days' => [1]])->saveQuietly();
    $calendar = app(EmployeeWorkCalendarService::class);
    $oldMonth = $calendar->forEmployee($employee, Carbon::parse('2020-04-14'), Carbon::parse('2020-04-20'));
    $november = $calendar->forEmployee($employee, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-05'));

    expect($oldMonth['2020-04-14']['state'])->toBe('not_employed')
        ->and($oldMonth['2020-04-15']['state'])->toBe('planned_work')
        ->and($oldMonth['2020-04-19']['state'])->toBe('regular_day_off')
        ->and($november['2026-11-01']['state'])->toBe('regular_day_off')
        ->and($november['2026-11-02']['state'])->toBe('planned_work')
        ->and($november->where('schedule_known', false))->toBeEmpty();
});

it('keeps an approved day off on top of the reconstructed historical schedule', function () {
    $employee = User::findOrFail(21);
    $request = DB::table('day_off_requests')->insertGetId([
        'user_id' => $employee->id,
        'status' => 'approved',
    ]);
    DB::table('day_off_request_days')->insert([
        'day_off_request_id' => $request,
        'user_id' => $employee->id,
        'date' => '2026-11-01',
        'status' => 'approved',
    ]);

    $day = Carbon::parse('2026-11-01', 'Europe/Rome');
    $calendar = app(EmployeeWorkCalendarService::class)->forEmployee($employee, $day, $day);

    expect($calendar['2026-11-01']['state'])->toBe('approved_absence')
        ->and($calendar['2026-11-01']['schedule_known'])->toBeTrue();
});

it('reads the profile schedule for an employee without a snapshot', function () {
    $employee = User::findOrFail(21)->replicate();
    $employee->forceFill(['work_started_at' => '2026-11-07', 'weekend_days' => [7]])->saveQuietly();

    $calendar = app(EmployeeWorkCalendarService::class)->forEmployee($employee, Carbon::parse('2026-11-06'), Carbon::parse('2026-11-09'));

    expect($calendar['2026-11-06']['state'])->toBe('not_employed')
        ->and($calendar['2026-11-07']['state'])->toBe('planned_work')
        ->and($calendar['2026-11-08']['state'])->toBe('regular_day_off')
        ->and($calendar['2026-11-09']['state'])->toBe('planned_work');
});

it('keeps pre-employment dates neutral even if an old request day is approved', function () {
    $employee = User::findOrFail(21);
    $requestId = DB::table('day_off_requests')->insertGetId([
        'user_id' => $employee->id,
        'status' => 'approved',
        'reason' => 'fixture',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('day_off_request_days')->insert([
        'day_off_request_id' => $requestId,
        'user_id' => $employee->id,
        'date' => '2019-12-31',
        'status' => 'approved',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $day = app(EmployeeWorkCalendarService::class)->forEmployee(
        $employee,
        Carbon::parse('2019-12-31'),
        Carbon::parse('2019-12-31'),
    )->get('2019-12-31');

    expect($day['state'])->toBe('not_employed')
        ->and($day['schedule_known'])->toBeTrue()
        ->and(collect($day['sources'])->first()['status'])->toBe('approved');
});

it('does not let rejected request days change the effective schedule', function () {
    $requestId = DB::table('day_off_requests')->insertGetId([
        'user_id' => 21,
        'status' => 'rejected',
        'reason' => 'fixture',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('day_off_request_days')->insert([
        'day_off_request_id' => $requestId,
        'user_id' => 21,
        'date' => '2026-11-06',
        'status' => 'rejected',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $day = app(EmployeeWorkCalendarService::class)->forEmployee(
        User::findOrFail(21),
        Carbon::parse('2026-11-06'),
        Carbon::parse('2026-11-06'),
    )->get('2026-11-06');

    expect($day['state'])->toBe('planned_work')
        ->and($day['pending'])->toBeFalse()
        ->and(collect($day['sources'])->first()['status'])->toBe('rejected');
});

it('preserves the category of a manually recorded absence in staffing and tomorrow summaries', function () {
    DB::table('employee_calendar_adjustments')->insert([
        'user_id' => 21,
        'starts_on' => '2026-11-04',
        'operation' => 'set_state',
        'category' => 'unpaid_leave',
        'previous_state' => json_encode(['state' => 'planned_work']),
        'new_state' => json_encode(['state' => 'approved_absence']),
        'actor_id' => null,
        'actor_name_snapshot' => 'fixture manager',
        'reason' => 'fixture',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $summary = app(CalendarSummaryService::class)->build('2026-11-04');
    $digest = app(SendTomorrowCalendarEventsNotification::class)
        ->renderStaffSummary(Carbon::parse('2026-11-04', 'Europe/Rome'), $summary);

    expect($summary['workers']['not_working'][0]->not_working_reason)->toBe('Неоплачиваемый отпуск')
        ->and($digest)->toContain('неоплачиваемый отпуск');
});

it('applies schedule versions only from their effective date', function () {
    $employee = User::findOrFail(21);
    $service = app(EmployeeWorkCalendarService::class);

    $employee->workScheduleVersions()->create([
        'effective_from' => '2026-11-06',
        'version_type' => 'schedule_change',
        'employment_start_date' => '2020-04-15',
        'weekend_days' => [5],
        'previous_values' => ['weekend_days' => [7]],
        'new_values' => ['employment_start_date' => '2020-04-15', 'weekend_days' => [5]],
        'reason' => 'Согласованная проверка effective date',
    ]);

    $projection = $service->forEmployee($employee, Carbon::parse('2026-11-05'), Carbon::parse('2026-11-06'));

    expect($projection->get('2026-11-05')['state'])->toBe('planned_work')
        ->and($projection->get('2026-11-06')['state'])->toBe('regular_day_off');
});

it('counts approved absence once, keeps pending separate, and marks missing schedule as unknown', function () {
    $employee = User::findOrFail(21);
    $pendingRequestId = DB::table('day_off_requests')->insertGetId([
        'user_id' => $employee->id,
        'status' => 'partially_approved',
        'reason' => 'private reason',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('day_off_request_days')->insert([
        'day_off_request_id' => $pendingRequestId,
        'user_id' => $employee->id,
        'date' => '2026-11-05',
        'status' => 'pending',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $approvedVacationId = DB::table('vacation_requests')->insertGetId([
        'user_id' => $employee->id,
        'status' => 'partially_approved',
        'reason' => 'private vacation reason',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('vacation_request_days')->insert([
        'vacation_request_id' => $approvedVacationId,
        'user_id' => $employee->id,
        'date' => '2026-11-05',
        'status' => 'approved',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $unknownUserId = DB::table('users')->insertGetId([
        'name' => 'График неизвестен',
        'role' => 'cleaner',
        'status' => 'approved',
        'is_active' => true,
        'work_started_at' => '2020-01-01',
        'weekend_days' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $summary = app(CalendarSummaryService::class)->build('2026-11-05');
    $projection = app(EmployeeWorkCalendarService::class)
        ->forEmployee($employee, Carbon::parse('2026-11-05'), Carbon::parse('2026-11-05'));
    $digest = app(SendTomorrowCalendarEventsNotification::class)
        ->renderStaffSummary(Carbon::parse('2026-11-05', 'Europe/Rome'), $summary);

    expect($projection->get('2026-11-05')['state'])->toBe('approved_absence')
        ->and($projection->get('2026-11-05')['pending'])->toBeTrue()
        ->and(count($projection->get('2026-11-05')['sources']))->toBe(2)
        ->and($summary['shift']['level'])->toBe('unknown')
        ->and($summary['workers']['total'])->toBe(2)
        ->and($summary['workers']['not_working_count'])->toBe(1)
        ->and($summary['workers']['unknown_count'])->toBe(1)
        ->and($summary['workers']['by_role']['cleaner']['absent_count'])->toBe(1)
        ->and($summary['workers']['by_role']['cleaner']['unknown_count'])->toBe(1)
        ->and($digest)->toContain('график клинеров подтверждён не полностью', 'График не подтверждён у <b>1</b> сотрудника')
        ->not->toContain('Все клинеры доступны')
        ->and(User::findOrFail($unknownUserId)->workScheduleVersions()->count())->toBe(0);
});


it('keeps an approved request effective after a manual schedule change to a working day', function () {
    $employee = User::findOrFail(21);
    DB::table('employee_calendar_adjustments')->insert([
        'user_id' => 21,
        'starts_on' => '2026-11-08',
        'operation' => 'set_state',
        'category' => 'other',
        'previous_state' => json_encode(['state' => 'regular_day_off']),
        'new_state' => json_encode(['state' => 'planned_work']),
        'actor_name_snapshot' => 'fixture manager',
        'reason' => 'Schedule swap',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $validator = app(\App\Services\Calendar\EmployeeCalendarConflictService::class);
    expect($validator->reason($employee, '2026-11-08', 'day_off'))->toBeNull();

    $request = DB::table('day_off_requests')->insertGetId([
        'user_id' => 21, 'status' => 'pending',
    ]);
    $row = DB::table('day_off_request_days')->insertGetId([
        'day_off_request_id' => $request, 'user_id' => 21,
        'date' => '2026-11-08', 'status' => 'pending',
    ]);
    expect($validator->reason($employee, '2026-11-08', 'day_off', $row))->toBeNull()
        ->and($validator->reason($employee, '2026-11-08', 'vacation'))->not->toBeNull();

    DB::table('day_off_request_days')->where('id', $row)->update(['status' => 'approved']);
    DB::table('day_off_requests')->where('id', $request)->update(['status' => 'approved']);

    $day = Carbon::parse('2026-11-08');
    $projection = app(EmployeeWorkCalendarService::class)->forEmployee($employee, $day, $day)->first();
    expect($projection['state'])->toBe('approved_absence')
        ->and($validator->reason($employee, '2026-11-08', 'day_off'))->not->toBeNull();
});

it('blocks individual regular days off but allows them inside a vacation period', function () {
    $employee = User::findOrFail(21);
    $validator = app(\App\Services\Calendar\EmployeeCalendarConflictService::class);

    expect($validator->reason($employee, '2026-11-08', 'day_off'))->not->toBeNull()
        ->and($validator->reason($employee, '2026-11-08', 'vacation'))->toBeNull()
        ->and($validator->reason($employee, '2026-11-06', 'day_off'))->toBeNull()
        ->and($validator->reason($employee, '2019-12-31', 'day_off'))->not->toBeNull();
});

it('revalidates a pending request against the changed schedule', function () {
    $employee = User::findOrFail(21);
    $request = DB::table('day_off_requests')->insertGetId([
        'user_id' => 21, 'status' => 'pending',
    ]);
    $row = DB::table('day_off_request_days')->insertGetId([
        'day_off_request_id' => $request, 'user_id' => 21,
        'date' => '2026-11-06', 'status' => 'pending',
    ]);
    $validator = app(\App\Services\Calendar\EmployeeCalendarConflictService::class);
    expect($validator->reason($employee, '2026-11-06', 'day_off', $row))->toBeNull();

    $employee->workScheduleVersions()->create([
        'effective_from' => '2026-11-06',
        'version_type' => 'schedule_change',
        'employment_start_date' => '2020-04-15',
        'weekend_days' => [5],
        'previous_values' => ['weekend_days' => [7]],
        'new_values' => ['employment_start_date' => '2020-04-15', 'weekend_days' => [5]],
        'reason' => 'Schedule changed',
    ]);
    expect($validator->reason($employee, '2026-11-06', 'day_off', $row))->not->toBeNull();
});


it('lets a designated planner set and reverse only its own supervisor day off with a reason', function (): void {
    \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-04 18:00', 'Europe/Rome'));
    try {
        $employee = User::findOrFail(21);
        $employee->forceFill(['role' => 'supervisor'])->saveQuietly();
        $actorId = DB::table('users')->insertGetId([
            'name' => 'Planning supervisor', 'role' => 'supervisor', 'status' => 'approved',
            'is_active' => true, 'work_started_at' => '2020-04-15', 'weekend_days' => '[7]',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $actor = User::findOrFail($actorId);
        $preview = Mockery::mock(\App\Services\RolePreviewContext::class);
        $preview->shouldReceive('assertWritable')->andReturnNull();
        app()->instance(\App\Services\RolePreviewContext::class, $preview);
        $service = app(\App\Services\Calendar\EmployeeWorkCalendarManagementService::class);
        $date = '2026-11-05';
        $day = Carbon::parse($date, 'Europe/Rome');
        $project = fn () => app(EmployeeWorkCalendarService::class)->forEmployee($employee, $day, $day)->get($date);

        expect(fn () => $service->syncShiftPlanDayOff($employee, $date, $actor, true, ' ', null))
            ->toThrow(\Illuminate\Validation\ValidationException::class);
        expect($project()['state'])->toBe('planned_work');
        $id = $service->syncShiftPlanDayOff($employee, $date, $actor, true, 'Согласовано', null);
        expect($project()['state'])->toBe('regular_day_off')
            ->and($employee->calendarAdjustments()->findOrFail($id)->reason)->toBe('Согласовано')
            ->and($service->syncShiftPlanDayOff($employee, $date, $actor, true, 'Согласовано', $id))->toBe($id)
            ->and($employee->calendarAdjustments()->count())->toBe(1);

        $changed = $service->syncShiftPlanDayOff($employee, $date, $actor, true, 'Новая причина', $id);
        expect($changed)->not->toBe($id)
            ->and($project()['state'])->toBe('regular_day_off')
            ->and($employee->calendarAdjustments()->count())->toBe(3);
        expect($service->syncShiftPlanDayOff($employee, $date, $actor, false, '', $changed))->toBeNull()
            ->and($project()['state'])->toBe('planned_work')
            ->and($employee->calendarAdjustments()->count())->toBe(4);
    } finally {
        \Carbon\CarbonImmutable::setTestNow();
    }
});


it('records a manual day off without rewriting a rejected request and protects active requests', function (): void {
    $employee = User::findOrFail(21);
    $actor = User::findOrFail(DB::table('users')->insertGetId([
        'name' => 'Supervisor', 'role' => 'supervisor', 'status' => 'approved',
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $preview = Mockery::mock(\App\Services\RolePreviewContext::class);
    $preview->shouldReceive('isActive')->andReturnFalse();
    app()->instance(\App\Services\RolePreviewContext::class, $preview);
    $service = app(\App\Services\Calendar\EmployeeWorkCalendarManagementService::class);
    $date = '2026-11-05';
    $request = DB::table('day_off_requests')->insertGetId([
        'user_id' => 21, 'status' => 'rejected', 'reason' => 'Original reason',
    ]);
    $row = DB::table('day_off_request_days')->insertGetId([
        'day_off_request_id' => $request, 'user_id' => 21, 'date' => $date, 'status' => 'rejected',
    ]);
    $day = Carbon::parse($date, 'Europe/Rome');
    $project = fn () => app(EmployeeWorkCalendarService::class)->forEmployee($employee, $day, $day)->first();
    $adjustment = $service->changeOperationalDay($employee, $date, 'approved_absence', $actor, 'Manual approval');
    expect($adjustment->category)->toBe('day_off')
        ->and($adjustment->reason)->toBe('Manual approval')
        ->and($project()['state'])->toBe('approved_absence')
        ->and(DB::table('day_off_request_days')->where('id', $row)->value('status'))->toBe('rejected');
    $service->changeOperationalDay($employee, $date, 'planned_work', $actor, 'Correction');
    expect($project()['state'])->toBe('planned_work');
    DB::table('day_off_request_days')->where('id', $row)->update(['status' => 'pending']);
    expect(fn () => $service->changeOperationalDay($employee, $date, 'approved_absence', $actor, 'Blocked'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});


it('preserves the reason of a manually assigned future regular day off', function (): void {
    $employee = User::findOrFail(21);
    $actor = User::findOrFail(DB::table('users')->insertGetId([
        'name' => 'Supervisor', 'role' => 'supervisor', 'status' => 'approved',
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $preview = Mockery::mock(\App\Services\RolePreviewContext::class);
    $preview->shouldReceive('isActive')->andReturnFalse();
    app()->instance(\App\Services\RolePreviewContext::class, $preview);
    $service = app(\App\Services\Calendar\EmployeeWorkCalendarManagementService::class);
    $date = '2026-11-05';
    expect(fn () => $service->changeOperationalDay($employee, $date, 'regular_day_off', $actor, ' '))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    $service->changeOperationalDay($employee, $date, 'regular_day_off', $actor, 'Согласованная замена смены');
    $days = app(EmployeeWorkCalendarService::class)->forEmployee($employee, Carbon::parse($date), Carbon::parse('2026-11-08'));
    expect($days[$date]['state'])->toBe('regular_day_off')
        ->and($days[$date]['sources'][0]['state'])->toBe('regular_day_off')
        ->and($days[$date]['sources'][0]['reason'])->toBe('Согласованная замена смены')
        ->and($days['2026-11-08']['state'])->toBe('regular_day_off')
        ->and($days['2026-11-08']['sources'])->toBe([]);
});


it('marks declined or cancelled requests without changing the underlying work day', function (): void {
    foreach (['2026-11-05' => 'rejected', '2026-11-06' => 'cancelled'] as $date => $status) {
        $request = DB::table('day_off_requests')->insertGetId([
            'user_id' => 21, 'status' => $status, 'reason' => 'Test request',
        ]);
        DB::table('day_off_request_days')->insert([
            'day_off_request_id' => $request, 'user_id' => 21, 'date' => $date, 'status' => $status,
        ]);
    }
    $days = app(EmployeeWorkCalendarService::class)->forEmployee(User::findOrFail(21), Carbon::parse('2026-11-05'), Carbon::parse('2026-11-08'));
    foreach (['2026-11-05','2026-11-06'] as $date) {
        expect($days[$date]['state'])->toBe('planned_work')->and($days[$date]['request_declined'])->toBeTrue();
    }
    expect($days['2026-11-08']['state'])->toBe('regular_day_off')->and($days['2026-11-08']['request_declined'])->toBeFalse();
});
