<?php

use App\Models\Task;
use App\Models\User;
use App\Services\Pulse\FocusDayService;
use App\Services\Tasks\PlannerTaskActions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('keeps a Focus completion personal, idempotent and reversible', function () {
    $original = config('database.default');
    config(['database.connections.focus_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'focus_test']);
    try {
        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->string('status');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('completed_at')->nullable();
        });
        Schema::create('task_assignees', function (Blueprint $table) {
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('user_id');
        });
        $migration = require database_path('migrations/2026_11_30_150000_create_focus_task_completions_table.php');
        $migration->up();
        DB::table('users')->insert([['id'=>1], ['id'=>2], ['id'=>3]]);
        $now = CarbonImmutable::parse('2026-11-30 11:00:00', 'Europe/Rome');
        DB::table('tasks')->insert(['id'=>1, 'assigned_to'=>1, 'status'=>'new', 'deadline_at'=>$now->addHour()]);
        DB::table('task_assignees')->insert([['task_id'=>1,'user_id'=>1], ['task_id'=>1,'user_id'=>2]]);
        $first = (new User)->forceFill(['id'=>1]);
        $second = (new User)->forceFill(['id'=>2]);
        $outsider = (new User)->forceFill(['id'=>3]);
        $service = app(FocusDayService::class);

        $service->setCompletion($first, 1, true, $now);
        app(PlannerTaskActions::class)->setCompletion($first, 1, true, $now->addMinute());

        expect(FocusDayService::outstanding($first)->count())->toBe(0)
            ->and(FocusDayService::outstanding($second)->count())->toBe(1)
            ->and(DB::table('focus_task_completions')->count())->toBe(1)
            ->and(DB::table('focus_task_completions')->value('completed_at'))->toBe($now->toDateTimeString())
            ->and(Task::findOrFail(1)->status)->toBe('new');

        expect(fn () => app(PlannerTaskActions::class)->setCompletion($outsider, 1, true, $now))->toThrow(HttpException::class);

        $service->setCompletion($first, 1, false, $now);
        expect(FocusDayService::outstanding($first)->count())->toBe(1)
            ->and(DB::table('focus_task_completions')->count())->toBe(0);
    } finally {
        DB::purge('focus_test');
        config(['database.default' => $original]);
    }
});

it('filters personal tasks by both direct assignment and additional assignees', function () {
    $original = config('database.default');
    config(['database.connections.focus_assigned_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'database.default' => 'focus_assigned_test']);
    try {
        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('assigned_to')->nullable();
            $table->string('status');
        });
        Schema::create('task_assignees', function (Blueprint $table) {
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('user_id');
        });
        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        DB::table('tasks')->insert([
            ['id' => 1, 'assigned_to' => 1, 'status' => 'new'],
            ['id' => 2, 'assigned_to' => 2, 'status' => 'new'],
            ['id' => 3, 'assigned_to' => 2, 'status' => 'new'],
            ['id' => 4, 'assigned_to' => 1, 'status' => 'done'],
            ['id' => 5, 'assigned_to' => null, 'status' => 'new'],
        ]);
        DB::table('task_assignees')->insert([
            ['task_id' => 1, 'user_id' => 1],
            ['task_id' => 2, 'user_id' => 1],
        ]);
        $viewer = (new User)->forceFill(['id' => 1, 'role' => 'admin']);

        expect(Task::query()->visibleFor($viewer)->assignedTo($viewer)->notClosed()->orderBy('id')->pluck('id')->all())
            ->toBe([1, 2]);
        expect(FocusDayService::assigned($viewer)->orderBy('id')->pluck('id')->all())->toBe([1, 2, 4]);
        expect(Task::query()->visibleFor($viewer)->assignedTo(2)->notClosed()->orderBy('id')->pluck('id')->all())
            ->toBe([2, 3]);
    } finally {
        DB::purge('focus_assigned_test');
        config(['database.default' => $original]);
    }
});
