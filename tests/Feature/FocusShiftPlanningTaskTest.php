<?php

use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\Pulse\FocusDayService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('puts tomorrow shift planning last for active managers and completes it for both on publication', function () {
    $original = config('database.default');
    config(['database.connections.focus_shift_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'focus_shift_test']);
    try {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role')->nullable();
            $table->string('status')->nullable();
            $table->boolean('is_active')->default(true);
            $table->date('work_started_at')->nullable();
            $table->json('weekend_days')->nullable();
        });
        foreach ([
            '2026_04_08_115509_create_day_off_requests_table',
            '2026_04_08_115519_create_day_off_request_days_table',
            '2026_04_14_181633_create_vacation_requests_table',
            '2026_04_14_181644_create_vacation_request_days_table',
            '2026_11_04_160000_create_employee_work_schedule_versions_table',
            '2026_11_04_160001_create_employee_calendar_adjustments_table',
            '2026_11_08_160003_create_employee_calendar_attendances_table',
        ] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('task_room_id')->nullable();
            $table->string('title');
            $table->boolean('is_academy_onboarding')->default(false);
            $table->string('status');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('completed_at')->nullable();
        });
        Schema::create('task_assignees', function (Blueprint $table) {
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('task_rooms', function (Blueprint $table) {
            $table->id();
            $table->text('description')->nullable();
        });
        Schema::create('shift_plans', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->timestamp('published_at')->nullable();
            $table->text('assignments')->nullable();
        });
        $migration = require database_path('migrations/2026_11_30_150000_create_focus_task_completions_table.php');
        $migration->up();
        (require database_path('migrations/2026_12_13_190000_create_daily_form_task_skips_table.php'))->up();
        (require database_path('migrations/2026_12_13_190100_create_daily_form_task_occurrences_table.php'))->up();
        DB::table('users')->insert([['id' => 1, 'name' => 'Admin'], ['id' => 2, 'name' => 'Supervisor'], ['id' => 3, 'name' => 'Cleaner']]);
        $now = CarbonImmutable::parse('2026-12-02 12:00:00', 'Europe/Rome');
        DB::table('tasks')->insert([
            ['id' => 1, 'assigned_to' => 1, 'title' => 'Поздняя задача', 'status' => 'new', 'starts_at' => $now->addHours(8)],
            ['id' => 2, 'assigned_to' => 1, 'title' => 'Ранняя задача', 'status' => 'new', 'starts_at' => $now->subHours(2)],
        ]);
        $calendar = Mockery::mock(EmployeeWorkCalendarService::class);
        $calendar->shouldReceive('forEmployee')->andReturn(collect());
        $service = new FocusDayService($calendar);
        $admin = (new User)->forceFill(['id' => 1, 'role' => 'admin', 'is_active' => true, 'status' => 'approved']);
        $supervisor = (new User)->forceFill(['id' => 2, 'role' => 'supervisor', 'is_active' => true, 'status' => 'approved']);
        $cleaner = (new User)->forceFill(['id' => 3, 'role' => 'cleaner', 'is_active' => true, 'status' => 'approved']);

        DB::table('shift_plans')->insert(['date' => $now->toDateString(), 'published_at' => $now->subDay(), 'assignments' => '[]']);
        $tasks = $service->snapshot($admin, $now)['tasks'];
        expect(array_column($tasks, 'title'))->toBe(['Ранняя задача', 'Поздняя задача', 'График дежурств'])
            ->and($tasks[2]['url'])->toBe(route('page-shift-plan', ['date' => $now->addDay()->toDateString()], false))
            ->and($tasks[2]['done'])->toBeFalse()
            ->and($tasks[2]['editable'])->toBeFalse()
            ->and(array_column($service->snapshot($supervisor, $now)['tasks'], 'kind'))->toBe(['shift_plan'])
            ->and($service->snapshot($supervisor, $now)['tasks'][0]['done'])->toBeFalse()
            ->and($service->snapshot($cleaner, $now)['tasks'])->toBe([])
            ->and($service->snapshot($admin, $now, $now->subDay())['tasks'])->toBe([]);

        $tomorrow = $now->addDay()->toDateString();
        $service->skipDailyForm($supervisor, 'shift_plan', $tomorrow, true, $now);
        $skipped = $service->snapshot($supervisor, $now)['tasks'][0];
        expect($skipped['daily_state'])->toBe('skipped')
            ->and($skipped['planner']['state'])->toBe('active')
            ->and($skipped['planner']['visibility'])->toBe('personally_hidden')
            ->and($skipped['planner']['completion_scope'])->toBe('shared')
            ->and($skipped['archived'])->toBeTrue()
            ->and($skipped['done'])->toBeFalse()
            ->and(collect($service->snapshot($admin, $now)['tasks'])->last()['daily_state'])->toBe('active');
        app(\App\Services\Tasks\PlannerTaskActions::class)->skipDailyForm($supervisor, 'shift_plan', $tomorrow, false, $now);
        expect($service->snapshot($supervisor, $now)['tasks'][0]['daily_state'])->toBe('active');
        $service->skipDailyForm($supervisor, 'shift_plan', $tomorrow, true, $now);

        DB::table('shift_plans')->insert(['date' => $tomorrow, 'published_at' => $now]);
        $publishedTasks = $service->snapshot($admin, $now)['tasks'];
        expect($publishedTasks[2]['done'])->toBeTrue()
            ->and($publishedTasks[2]['kind'])->toBe('shift_plan')
            ->and($service->snapshot($supervisor, $now)['tasks'][0]['done'])->toBeTrue()
            ->and($service->snapshot($supervisor, $now)['tasks'][0]['archived'])->toBeFalse();

        DB::table('shift_plans')->whereDate('date', $now->toDateString())->delete();
        Schema::create('daily_task_settings', function (Blueprint $table) {
            $table->string('kind')->primary();
            $table->boolean('enabled');
            $table->text('assignee_ids');
            $table->string('start_time')->nullable();
        });
        DB::table('daily_task_settings')->insert(['kind' => 'shift_plan', 'enabled' => true, 'assignee_ids' => '[1,2]', 'start_time' => '18:00']);
        $late = $service->snapshot($supervisor, $now)['tasks'];
        expect($late)->toHaveCount(1)
            ->and($late[0]['subtitle'])->toBe('На сегодня')
            ->and($late[0]['daily_state'])->toBe('expired')
            ->and($late[0]['archived'])->toBeTrue()
            ->and($late[0]['done'])->toBeFalse()
            ->and($late[0]['overdue'])->toBeFalse()
            ->and($late[0]['url'])->toBe(route('page-shift-plan', ['date' => $now->toDateString()], false))
            ->and(\App\Services\ShiftPlanService::defaultDate($now))->toBe($now->toDateString());
        $morning = $service->snapshot($supervisor, $now->setTime(8, 59))['tasks'];
        expect($morning[0]['daily_state'])->toBe('active')
            ->and($morning[0]['archived'])->toBeFalse();
        $deadline = $service->snapshot($supervisor, $now->setTime(9, 0))['tasks'];
        expect($deadline[0]['daily_state'])->toBe('expired');
        $evening = $service->snapshot($supervisor, $now->addHours(7))['tasks'];
        expect(array_column($evening, 'subtitle'))->toBe(['На сегодня', 'На завтра']);
        DB::table('shift_plans')->insert(['date' => $now->toDateString(), 'published_at' => $now, 'assignments' => '[]']);
        expect($service->snapshot($supervisor, $now)['tasks'][0]['done'])->toBeTrue()
            ->and(\App\Services\ShiftPlanService::defaultDate($now))->toBe($now->addDay()->toDateString());
    } finally {
        DB::purge('focus_shift_test');
        config(['database.default' => $original]);
    }
});

it('compiles the actual shift plan view into valid PHP before rendering any work rows', function (): void {
    $source = file_get_contents(resource_path('views/components/tasks/⚡page-shift-plan.blade.php'));
    $parts = explode('?>', $source, 2);
    expect($parts)->toHaveCount(2);
    $compiled = \Illuminate\Support\Facades\Blade::compileString($parts[1]);
    expect(token_get_all($compiled, TOKEN_PARSE))->not->toBeEmpty();
});


it('compiles the closing form and its shared date component', function (): void {
    $source = file_get_contents(resource_path('views/components/tasks/⚡page-shift-close.blade.php'));
    $parts = explode('?>', $source, 2);
    expect($parts)->toHaveCount(2);
    expect(token_get_all(\Illuminate\Support\Facades\Blade::compileString($parts[1]), TOKEN_PARSE))->not->toBeEmpty();
    $date = file_get_contents(resource_path('views/components/mobile/shift-date.blade.php'));
    expect(token_get_all(\Illuminate\Support\Facades\Blade::compileString($date), TOKEN_PARSE))->not->toBeEmpty();
});

it('uses the shared planner calendar and locally opens the shift assignment sheet with scoped chrome', function (): void {
    $source = file_get_contents(resource_path('views/components/tasks/⚡page-shift-plan.blade.php'));
    expect($source)
        ->toContain('PlannerCalendarLink::forDay(')
        ->toContain('x-on:click="openShiftPerson(')
        ->toContain(':show-close="false" :footer-border="false"')
        ->toContain(':focus-aligned=')
        ->not->toContain('font-semibold text-[#317AB4] underline');
    $sheet = file_get_contents(resource_path('views/components/mobile/bottom-sheet.blade.php'));
    expect(token_get_all(\Illuminate\Support\Facades\Blade::compileString($sheet), TOKEN_PARSE))->not->toBeEmpty();
    expect($sheet)->toContain("'showClose' => true, 'footerBorder' => true");
});
