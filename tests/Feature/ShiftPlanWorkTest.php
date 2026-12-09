<?php

use App\Models\ShiftPlan;
use App\Models\Task;
use App\Models\User;
use App\Services\Pulse\FocusDayService;
use App\Services\Tasks\ShiftPlanWork;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Tests\Support\TrisAuthTestDatabase::migrate();
    foreach ([
        '2026_05_16_102210_create_task_rooms_table.php',
        '2026_05_16_113125_create_task_boards_table.php',
        '2026_05_16_113126_create_task_board_columns_table.php',
        '2026_05_16_102211_create_tasks_table.php',
        '2026_05_16_115025_create_task_assignees_table.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
    Schema::table('tasks', function (Blueprint $table): void {
        $table->string('type')->default('general');
        $table->unsignedBigInteger('apartment_id')->nullable();
        $table->unsignedBigInteger('subject_employee_id')->nullable();
        $table->boolean('is_academy_onboarding')->default(false);
    });
    Schema::create('focus_task_completions', function (Blueprint $table): void {
        $table->unsignedBigInteger('task_id');
        $table->unsignedBigInteger('user_id');
        $table->timestamp('completed_at');
        $table->unique(['task_id', 'user_id']);
    });
    $this->actor = User::factory()->create(['role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->first = User::factory()->create(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->second = User::factory()->create(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->plan = new ShiftPlan(['tasks' => [['legacy_id' => 999]]]);
    $this->date = '2026-12-08';
    $this->row = [
        'source' => 'shift-work-v2', 'key' => (string) Str::uuid(), 'type' => 'general',
        'assignees' => [$this->first->id, $this->second->id], 'apartment_id' => null,
        'subject_employee_id' => null, 'start' => '09:00', 'end' => '10:00',
        'title' => 'Проверить остатки', 'note' => 'Совместное поручение',
    ];
    $this->sync = function (array $rows): array {
        $tasks = DB::transaction(fn () => app(ShiftPlanWork::class)->sync($this->plan, $this->actor, $this->date, $rows));
        $this->plan->tasks = $tasks;
        return ShiftPlanWork::rows($this->plan);
    };
});

it('creates one task for both teammates and updates it without duplicates', function (): void {
    $id = ($this->sync)([$this->row])[0]['task_id'];
    expect(FocusDayService::assigned($this->first)->sole()->id)->toBe($id);
    expect(FocusDayService::assigned($this->second)->sole()->id)->toBe($id);
    expect(FocusDayService::assigned($this->actor)->count())->toBe(0);
    $this->row['start'] = '09:30';
    expect(($this->sync)([$this->row])[0]['task_id'])->toBe($id);
    expect(Task::query()->count())->toBe(1);
    expect(Task::findOrFail($id)->starts_at->format('H:i'))->toBe('09:30');
    expect($this->plan->tasks[0])->toBe(['legacy_id' => 999]);
});

it('cancels only removed pending work and keeps unrelated legacy entries', function (): void {
    $id = ($this->sync)([$this->row])[0]['task_id'];
    expect(($this->sync)([]))->toBe([]);
    expect(Task::findOrFail($id)->status)->toBe('cancelled');
    expect($this->plan->tasks)->toBe([['legacy_id' => 999]]);
});

it('does not silently reset an already completed personal assignment', function (): void {
    $id = ($this->sync)([$this->row])[0]['task_id'];
    DB::table('focus_task_completions')->insert(['task_id' => $id, 'user_id' => $this->first->id, 'completed_at' => now()]);
    expect(($this->sync)([$this->row])[0]['task_id'])->toBe($id);
    $this->row['start'] = '09:30';
    expect(fn () => ($this->sync)([$this->row]))->toThrow(ValidationException::class);
    expect(fn () => ($this->sync)([]))->toThrow(ValidationException::class);
    expect(Task::findOrFail($id)->status)->toBe('new');
    expect(DB::table('focus_task_completions')->where('task_id', $id)->count())->toBe(1);
});


it('creates separate untimed duties without duplicating explicit work or creating fake controls', function (): void {
    ($this->sync)([$this->row]);
    $rows = ShiftPlanWork::activityRows([
        ['user_id' => $this->actor->id, 'activities' => ['schedule', 'duty', 'admin', 'control', 'home'], 'districts' => ['lambrate', 'lodi'], 'note' => 'Комментарий'],
        ['user_id' => $this->first->id, 'activities' => [], 'calendar_status' => 'off'],
    ]);
    expect(array_column($rows, 'title'))->toBe(['Дежурство · Lambrate + Lodi', 'Админ · Lambrate + Lodi', 'Контроль'])
        ->and(array_unique(array_column($rows, 'type')))->toBe(['general']);
    $sync = function () use ($rows): array {
        $this->plan->tasks = DB::transaction(fn () => app(ShiftPlanWork::class)->sync($this->plan, $this->actor, $this->date, $rows, ShiftPlanWork::ACTIVITY_SOURCE));
        return ShiftPlanWork::rows($this->plan, ShiftPlanWork::ACTIVITY_SOURCE);
    };
    $ids = array_column($sync(), 'task_id');
    expect($ids)->toHaveCount(3)
        ->and(array_column($sync(), 'task_id'))->toBe($ids)
        ->and(Task::query()->count())->toBe(4)
        ->and(ShiftPlanWork::rows($this->plan))->toHaveCount(1)
        ->and(FocusDayService::assigned($this->actor)->count())->toBe(3)
        ->and(Task::findOrFail($ids[0])->deadline_at)->toBeNull();
});
