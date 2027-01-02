<?php

use App\Models\Task;
use App\Models\TaskRecurrence;
use App\Models\User;
use App\Services\Tasks\TaskRecurrenceService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->originalConnection = config('database.default');
    config([
        'database.connections.recurrences' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
        'database.default' => 'recurrences',
    ]);
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    foreach ([
        '2026_05_16_102210_create_task_rooms_table.php',
        '2026_05_16_113125_create_task_boards_table.php',
        '2026_05_16_113126_create_task_board_columns_table.php',
        '2026_05_16_102211_create_tasks_table.php',
        '2026_05_16_115025_create_task_assignees_table.php',
        '2026_05_16_113130_create_task_checklist_items_table.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
    Schema::table('tasks', function (Blueprint $table): void {
        $table->string('type')->default('general');
        $table->boolean('is_academy_onboarding')->default(false);
        $table->boolean('deadline_has_time')->default(true);
        $table->unsignedSmallInteger('duration_minutes')->nullable();
    });
    Schema::table('task_checklist_items', function (Blueprint $table): void {
        $table->timestamp('deadline_at')->nullable();
    });
    (require database_path('migrations/2026_12_31_130000_create_task_recurrences.php'))->up();
    (require database_path('migrations/2027_01_01_120000_add_task_categories_and_reminders.php'))->up();

    DB::table('users')->insert([['id' => 1, 'name' => 'Owner'], ['id' => 2, 'name' => 'Partner']]);
    $room = \App\Models\TaskRoom::create(['title' => 'Test']);
    $room->users()->attach([1, 2]);
    $board = $room->boards()->create(['title' => 'Test']);
    $column = $board->columns()->create(['title' => 'New', 'slug' => 'new', 'sort_order' => 10]);
    $this->now = CarbonImmutable::parse('2026-03-27 09:00:00', 'Europe/Rome');
    $this->task = Task::create([
        'task_room_id' => $room->id, 'task_board_id' => $board->id, 'task_board_column_id' => $column->id,
        'created_by' => 1, 'assigned_to' => 1, 'title' => 'Repeat', 'type' => 'general',
        'starts_at' => '2026-03-27 09:15:00', 'deadline_at' => '2026-03-27 23:59:59',
        'deadline_has_time' => false, 'duration_minutes' => 30,
        'category' => 'Planning', 'reminder_policy' => 'auto',
    ]);
    $this->task->assignees()->attach([1, 2]);
    $this->task->checklistItems()->create(['title' => 'Step', 'deadline_at' => '2026-03-27 09:30:00']);
});

afterEach(function () {
    DB::purge('recurrences');
    config(['database.default' => $this->originalConnection]);
});

it('creates independent dated occurrences and is idempotent while preserving local time across DST', function () {
    $service = app(TaskRecurrenceService::class);
    $series = $service->start($this->task, 'daily', [], $this->now);
    expect($series->tasks()->count())->toBe(43);

    $next = $series->tasks()->whereDate('occurs_on', '2026-03-29')->sole();
    expect($next->starts_at->format('Y-m-d H:i'))->toBe('2026-03-29 09:15')
        ->and($next->deadline_at->format('Y-m-d H:i:s'))->toBe('2026-03-29 23:59:59')
        ->and($next->deadline_has_time)->toBeFalse()
        ->and($next->duration_minutes)->toBe(30)
        ->and($next->category)->toBe('Planning')
        ->and($next->reminder_at->format('Y-m-d H:i'))->toBe('2026-03-29 09:15')
        ->and($next->assignees()->orderBy('users.id')->pluck('users.id')->all())->toBe([1, 2])
        ->and($next->checklistItems()->sole()->deadline_at->format('H:i'))->toBe('09:30');
    $this->task->checklistItems()->sole()->toggleDone(1);
    $this->task->update(['status' => 'done']);
    expect($next->fresh()->status)->toBe('new')
        ->and($next->checklistItems()->sole()->is_done)->toBeFalse();

    $service->extend($series->id, $this->now);
    expect($series->tasks()->count())->toBe(43);
    $service->extendAll($this->now->addDay());
    expect($series->tasks()->count())->toBe(44);
});

it('stops future occurrences without deleting the current task or history', function () {
    $service = app(TaskRecurrenceService::class);
    $series = $service->start($this->task, 'weekly', [], $this->now);
    expect($series->tasks()->count())->toBe(7);
    $owner = (new User)->forceFill(['id' => 1]);
    $service->stop($series, $owner, $this->now);
    expect($series->fresh()->stopped_at)->not->toBeNull()
        ->and($this->task->fresh()->status)->toBe('new')
        ->and($series->tasks()->notClosed()->count())->toBe(1);
    $service->extend($series->id, $this->now->addMonths(3));
    expect($series->tasks()->count())->toBe(7);
});

it('keeps date-only tasks silent and recalculates automatic reminders when timing changes', function () {
    $task = $this->task;
    $task->update(['starts_at' => null]);
    expect($task->fresh()->reminder_at)->toBeNull();

    $task->update(['deadline_has_time' => true, 'deadline_at' => '2026-03-27 12:00:00']);
    expect($task->fresh()->reminder_at->format('H:i'))->toBe('12:00');

    $task->update(['reminder_policy' => 'custom', 'reminder_at' => '2026-03-27 10:00:00']);
    $task->update(['deadline_at' => '2026-03-27 13:00:00']);
    expect($task->fresh()->reminder_at->format('H:i'))->toBe('10:00');

    $task->update(['reminder_policy' => 'none']);
    expect($task->fresh()->reminder_at)->toBeNull();
});

it('processes a due reminder once and ignores completed tasks', function () {
    $task = $this->task;
    $task->update(['reminder_policy' => 'custom', 'reminder_at' => now()->subMinute()]);
    $closed = $task->replicate();
    $closed->fill(['title' => 'Closed', 'status' => 'done'])->save();

    $telegram = \Mockery::mock(\App\Services\Tasks\TaskTelegramNotificationService::class);
    $telegram->shouldReceive('notifyTaskReminder')->once()->with(\Mockery::on(fn (Task $candidate) => $candidate->id === $task->id));
    $this->app->instance(\App\Services\Tasks\TaskTelegramNotificationService::class, $telegram);

    $this->artisan('tasks:send-reminders')->assertSuccessful();
    $this->artisan('tasks:send-reminders')->assertSuccessful();
    expect($task->fresh()->reminder_processed_at)->not->toBeNull()
        ->and($closed->fresh()->reminder_processed_at)->toBeNull();
});

it('opens the compact task creation form from the planner with the selected date', function () {
    $admin = User::findOrFail(1)->forceFill(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($admin);

    \Livewire\Livewire::withQueryParams(['create' => 1, 'planner' => 1, 'date' => '2027-01-03'])
        ->test('tasks.page-tasks')
        ->assertSet('createTaskOpen', true)
        ->assertSet('deadlineDate', '2027-01-03')
        ->assertSet('assigneeIds', [1])
        ->assertSee('Что нужно сделать?')
        ->assertSee('Создать задачу')
        ->call('addSubtask')
        ->assertSet('subtasks.0.title', '');
});

it('opens the compact task form from a planner URL without a date key', function () {
    $admin = User::findOrFail(1)->forceFill(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($admin);

    \Livewire\Livewire::withQueryParams(['create' => 1, 'planner' => 1])
        ->test('tasks.page-tasks')
        ->assertSet('createTaskOpen', true)
        ->assertSet('deadlineDate', now('Europe/Rome')->toDateString())
        ->assertSee('Создать задачу');
});
