<?php

use App\Models\Task;
use App\Models\User;
use App\Services\Pulse\FocusDayService;
use App\Services\Tasks\PlannerTaskActions;
use App\Services\Tasks\PlannerTaskQueries;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->originalConnection = config('database.default');
    config(['database.connections.subtasks' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.default' => 'subtasks']);
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name')->default('Test');
    });
    Schema::create('tasks', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('assigned_to');
        $table->string('status')->default('new');
        $table->boolean('is_academy_onboarding')->default(false);
        $table->timestamp('starts_at')->nullable();
        $table->timestamp('deadline_at')->nullable();
        $table->timestamp('completed_at')->nullable();
    });
    Schema::create('task_assignees', function (Blueprint $table) {
        $table->unsignedBigInteger('task_id');
        $table->unsignedBigInteger('user_id');
        $table->timestamps();
    });
    (require database_path('migrations/2026_05_16_113130_create_task_checklist_items_table.php'))->up();
    (require database_path('migrations/2026_11_30_150000_create_focus_task_completions_table.php'))->up();
    $this->now = CarbonImmutable::now('Europe/Rome');
    DB::table('users')->insert([['id' => 1], ['id' => 2]]);
    foreach ([1, 2] as $id) {
        DB::table('tasks')->insert(['id' => $id, 'assigned_to' => $id, 'starts_at' => $this->now]);
    }
    $this->actor = (new User)->forceFill(['id' => 1, 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->task = Task::findOrFail(1);
    $this->row = $this->task->checklistItems()->create(['title' => 'Первый', 'sort_order' => 10]);
});

afterEach(function () {
    DB::purge('subtasks');
    config(['database.default' => $this->originalConnection]);
});

it('saves shared subtask marks idempotently without completing the parent', function () {
    $actions = app(PlannerTaskActions::class);
    $actions->setSubtaskCompletion($this->actor, 1, $this->row->id, true, $this->now);
    DB::table('task_assignees')->insert(['task_id' => 1, 'user_id' => 2]);
    $actions->setSubtaskCompletion((new User)->forceFill(['id' => 2]), 1, $this->row->id, true, $this->now);
    expect($this->row->refresh()->is_done)->toBeTrue()
        ->and($this->row->done_by)->toBe(1)
        ->and($this->task->refresh()->status)->toBe('new')
        ->and(DB::table('focus_task_completions')->count())->toBe(0);
    $actions->setSubtaskCompletion($this->actor, 1, $this->row->id, false, $this->now);
    expect($this->row->refresh()->is_done)->toBeFalse()
        ->and($this->row->done_at)->toBeNull()->and($this->row->done_by)->toBeNull();
});

it('rejects foreign items, unassigned tasks, closed tasks and onboarding', function () {
    $other = Task::findOrFail(2)->checklistItems()->create(['title' => 'Чужой']);
    $mark = fn ($task, $row) => app(PlannerTaskActions::class)->setSubtaskCompletion($this->actor, $task, $row->id, true, $this->now);
    expect(fn () => $mark(1, $other))->toThrow(ModelNotFoundException::class);
    expect(fn () => $mark(2, $other))->toThrow(HttpException::class);
    DB::table('tasks')->where('id', 1)->update(['status' => 'done']);
    expect(fn () => $mark(1, $this->row))->toThrow(HttpException::class);
    DB::table('tasks')->where('id', 1)->update(['status' => 'new', 'is_academy_onboarding' => true]);
    expect(fn () => $mark(1, $this->row))->toThrow(HttpException::class);
    expect($other->refresh()->is_done)->toBeFalse()->and($this->row->refresh()->is_done)->toBeFalse();
});

it('preserves identity and completion during edits, moves and deletion', function () {
    $next = $this->task->checklistItems()->create(['title' => 'Второй', 'sort_order' => 20]);
    $next->toggleDone(1);
    $next->update(['title' => 'Новый']);
    $next->moveBy(-1);
    $next->moveBy(-1);
    expect($this->task->checklistItems()->pluck('title')->all())->toBe(['Новый', 'Первый']);
    $next->moveBy(1);
    expect($this->task->checklistItems()->pluck('id')->all())->toBe([$this->row->id, $next->id]);
    $this->row->delete();
    expect($this->task->checklistItems()->sole()->is_done)->toBeTrue();
});

it('validates planner requests and persists a mark through the shell endpoint', function () {
    config(['mobile_preview.shell_enabled' => true]);
    $url = route('focus.task.subtask', ['task' => 1, 'item' => $this->row->id], false);
    $this->actingAs($this->actor)->postJson($url, ['done' => 'invalid'])->assertUnprocessable();
    $this->postJson($url, ['done' => true])->assertOk()->assertJsonPath('ok', true);
    expect($this->row->refresh()->is_done)->toBeTrue();
});

it('projects only the assigned task rows in editor order without user metadata', function () {
    $this->actor->role = 'admin';
    $this->task->checklistItems()->create(['title' => 'Начало', 'sort_order' => 5]);
    Task::findOrFail(2)->checklistItems()->create(['title' => 'Чужой']);
    $this->row->toggleDone(1);
    $snapshot = app(FocusDayService::class)->snapshot($this->actor, $this->now);
    expect($snapshot['tasks'])->toHaveCount(1);
    $items = $snapshot['tasks'][0]['subtasks'];
    expect(array_column($items, 'title'))->toBe(['Начало', 'Первый'])
        ->and($items[1])->toBe([
            'id' => $this->row->id,
            'title' => 'Первый',
            'done' => true,
            'url' => '/focus/tasks/1/subtasks/'.$this->row->id,
        ]);
});

it('keeps unscheduled and previously planned unfinished tasks in today until completion', function () {
    $day = $this->now->startOfDay();
    DB::table('tasks')->insert([
        ['id' => 3, 'assigned_to' => 1, 'starts_at' => null, 'deadline_at' => null],
        ['id' => 4, 'assigned_to' => 1, 'starts_at' => $day->subDay(), 'deadline_at' => $day->addDays(3)],
        ['id' => 5, 'assigned_to' => 1, 'starts_at' => $day->addDay(), 'deadline_at' => null],
        ['id' => 6, 'assigned_to' => 2, 'starts_at' => null, 'deadline_at' => null],
    ]);
    $ids = fn ($date, $carry) => PlannerTaskQueries::forDay($this->actor, $date, $carry)
        ->orderBy('id')->pluck('id')->all();
    expect($ids($day, true))->toBe([1, 3, 4])
        ->and($ids($day->addDay(), false))->toBe([5]);

    DB::table('focus_task_completions')->insert([
        'task_id' => 3, 'user_id' => 1, 'completed_at' => $day->subDay(),
    ]);
    expect($ids($day, true))->toBe([1, 4]);
});
