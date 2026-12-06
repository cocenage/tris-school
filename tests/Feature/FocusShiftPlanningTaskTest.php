<?php

use App\Models\ShiftPlan;
use App\Models\Task;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\Pulse\FocusDayService;
use App\Services\ShiftPlanService;
use App\Services\Tasks\ShiftPlanningTaskService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('assigns one daily shift-planning task to explicit staff and closes it atomically on publication', function () {
    $original = config('database.default');
    config(['database.connections.focus_shift_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'focus_shift_test']);

    try {
        $now = CarbonImmutable::parse('2026-12-07 12:00:00', 'Europe/Rome');
        $this->travelTo($now);
        $date = $now->addDay()->toDateString();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role');
            $table->string('status')->default('approved');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('task_rooms', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status')->default('active');
            $table->string('icon')->nullable();
            $table->timestamps();
        });
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->unsignedBigInteger('task_room_id')->nullable();
            $table->unsignedBigInteger('apartment_id')->nullable();
            $table->string('title');
            $table->string('type')->default('general');
            $table->string('status')->default('new');
            $table->string('priority')->default('normal');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_05_16_115025_create_task_assignees_table.php',
            '2026_11_15_000000_create_shift_duties_table.php',
            '2026_11_30_150000_create_focus_task_completions_table.php',
            '2026_12_02_210000_create_shift_plans_table.php',
            '2026_12_07_010000_add_recurring_shift_planning_tasks.php',
        ] as $filename) {
            (require database_path('migrations/'.$filename))->up();
        }

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin', 'role' => 'admin'],
            ['id' => 2, 'name' => 'First', 'role' => 'supervisor'],
            ['id' => 3, 'name' => 'Second', 'role' => 'supervisor'],
            ['id' => 4, 'name' => 'Outsider', 'role' => 'supervisor'],
            ['id' => 5, 'name' => 'Cleaner', 'role' => 'cleaner'],
        ]);
        DB::table('tasks')->insert([
            ['id' => 1, 'assigned_to' => 2, 'title' => 'Поздняя задача', 'status' => 'new', 'starts_at' => $now->addHours(8)],
            ['id' => 2, 'assigned_to' => 2, 'title' => 'Ранняя задача', 'status' => 'new', 'starts_at' => $now->subHours(2)],
        ]);

        $admin = User::findOrFail(1);
        $first = User::findOrFail(2);
        $second = User::findOrFail(3);
        $outsider = User::findOrFail(4);
        $cleaner = User::findOrFail(5);

        $calendar = Mockery::mock(EmployeeWorkCalendarService::class);
        $calendar->shouldReceive('forEmployee')->andReturn(collect());
        $calendar->shouldReceive('forEmployees')->andReturn(
            collect([1, 2, 3, 4])->mapWithKeys(fn ($id) => [$id => collect([$date => ['state' => 'planned_work']])])
        );
        app()->instance(EmployeeWorkCalendarService::class, $calendar);

        $focus = new FocusDayService($calendar);
        $planning = app(ShiftPlanningTaskService::class);
        $publisher = app(ShiftPlanService::class);

        $planning->sync($now);
        expect($planning->task($date))->toBeNull();
        expect(fn () => $planning->configure($first, true, [2, 3]))->toThrow(HttpException::class);
        expect(fn () => $planning->configure($admin, true, [5]))->toThrow(ValidationException::class);

        $planning->configure($admin, true, [2, 3]);
        $task = $planning->task($date);
        $planning->sync($now);
        $planning->sync($now);
        expect(Task::query()->where('type', 'shift_plan')->count())->toBe(1)
            ->and($planning->task($date)->id)->toBe($task->id)
            ->and($task->completion_mode)->toBe('any')
            ->and($task->assignees()->pluck('users.id')->sort()->values()->all())->toBe([2, 3])
            ->and(Task::query()->visibleFor($outsider)->whereKey($task->id)->exists())->toBeFalse()
            ->and($planning->canOpen($outsider))->toBeFalse()
            ->and($planning->canOpen($cleaner))->toBeFalse();

        $tasks = $focus->snapshot($first, $now)['tasks'];
        expect(array_column($tasks, 'title'))->toBe(['Ранняя задача', 'Поздняя задача', 'Планирование смены'])
            ->and($tasks[2]['id'])->toBe($task->id)
            ->and($tasks[2]['url'])->toBe(route('page-shift-plan', [], false))
            ->and($tasks[2]['done'])->toBeFalse()
            ->and($tasks[2]['editable'])->toBeFalse()
            ->and($tasks[2]['completion_url'])->toBeNull()
            ->and($focus->snapshot($second, $now)['tasks'][0]['id'])->toBe($task->id)
            ->and($focus->snapshot($admin, $now)['tasks'])->toBe([])
            ->and($focus->snapshot($outsider, $now)['tasks'])->toBe([])
            ->and($focus->snapshot($cleaner, $now)['tasks'])->toBe([]);

        expect($planning->canOpen($first))->toBeTrue()
            ->and($task->fresh()->isDone())->toBeFalse();
        expect(fn () => $focus->setCompletion($first, $task->id, true, $now))->toThrow(HttpException::class);
        expect(fn () => $task->markAsDone())->toThrow(HttpException::class);

        $assignments = collect([1, 2, 3, 4])->map(fn ($id) => [
            'user_id' => $id,
            'activities' => ['schedule'],
            'districts' => [],
            'note' => '',
        ])->all();

        expect(fn () => $publisher->publish($outsider, $date, $assignments))->toThrow(HttpException::class);
        expect(fn () => $publisher->publish($first, $date, []))->toThrow(ValidationException::class);
        expect($task->fresh()->isDone())->toBeFalse();

        $published = $publisher->publish($first, $date, $assignments);
        expect($published->published_by)->toBe($first->id)
            ->and($task->fresh()->isDone())->toBeTrue()
            ->and($task->fresh()->completed_by)->toBe($first->id)
            ->and(FocusDayService::outstanding($first)->whereKey($task->id)->exists())->toBeFalse()
            ->and(FocusDayService::outstanding($second)->whereKey($task->id)->exists())->toBeFalse()
            ->and($focus->snapshot($second, $now)['tasks'][0]['done'])->toBeTrue();

        expect(fn () => $publisher->publish($second, $date, $assignments))->toThrow(ValidationException::class);
        $planning->sync($now);
        expect(ShiftPlan::query()->count())->toBe(1)
            ->and(Task::query()->where('type', 'shift_plan')->count())->toBe(1)
            ->and($task->fresh()->completed_by)->toBe($first->id);

        $planning->sync($now->addDay());
        expect($planning->task($now->addDays(2)->toDateString())->id)->not->toBe($task->id)
            ->and(Task::query()->where('type', 'shift_plan')->count())->toBe(2);

    } finally {
        $this->travelBack();
        DB::purge('focus_shift_test');
        config(['database.default' => $original]);
    }
});
