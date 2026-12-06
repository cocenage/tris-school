<?php

use App\Models\Instruction;
use App\Models\Task;
use App\Models\User;
use App\Services\Learning\LearningCatalog;
use App\Services\Tasks\AcademyOnboardingTask;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Tests\Support\TrisAuthTestDatabase::migrate();
    (require database_path('migrations/2026_07_31_160000_create_user_form_guides_table.php'))->up();
    (require database_path('migrations/2026_04_27_033156_create_instruction_categories_table.php'))->up();
    (require database_path('migrations/2026_04_27_033240_create_instructions_table.php'))->up();
    (require database_path('migrations/2026_11_15_000100_create_learning_lesson_progress_table.php'))->up();
    Schema::create('tasks', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('assigned_to');
        $table->unsignedBigInteger('task_board_id')->nullable();
        $table->unsignedBigInteger('task_board_column_id')->nullable();
        $table->string('title');
        $table->string('type')->default('general');
        $table->string('status')->default('new');
        $table->timestamp('completed_at')->nullable();
        $table->timestamp('cancelled_at')->nullable();
        $table->timestamps();
    });
    Schema::create('task_boards', function (Blueprint $table): void { $table->id(); });
    (require database_path('migrations/2026_12_05_230000_add_academy_onboarding_task_flags.php'))->up();
    $this->employee = User::factory()->create(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->other = User::factory()->create(['role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->first = Instruction::create(['title' => 'Первый урок', 'slug' => 'first', 'status' => 'published', 'is_public' => true]);
    $this->second = Instruction::create(['title' => 'Второй урок', 'slug' => 'second', 'status' => 'published', 'is_public' => true]);
    $this->task = Task::forceCreate(['assigned_to' => $this->employee->id, 'title' => 'Обучение', 'status' => 'new', 'is_academy_onboarding' => true]);
    $this->actingAs($this->employee);
});

it('blocks manually closing or deleting a mandatory learning task', function (): void {
    expect(fn () => $this->task->markAsDone())->toThrow(HttpException::class);
    expect(fn () => $this->task->fresh()->update(['status' => 'cancelled']))->toThrow(HttpException::class);
    expect(fn () => $this->task->fresh()->delete())->toThrow(HttpException::class);
    expect($this->task->fresh()->status)->toBe('new');
});

it('keeps the first task until all six guide steps have been acknowledged in order', function (): void {
    $this->postJson(route('form-guides.academy'), ['step' => 6])->assertUnprocessable();
    $this->postJson(route('form-guides.seen'), ['guide_key' => AcademyOnboardingTask::GUIDE_PREFIX.'6'])->assertUnprocessable();
    for ($step = 1; $step <= 5; $step++) {
        $this->postJson(route('form-guides.academy'), ['step' => $step])->assertOk()->assertJson(['progress' => $step, 'complete' => false]);
        expect($this->task->fresh()->status)->toBe('new');
    }
    $this->actingAs($this->other)->postJson(route('form-guides.academy'), ['step' => 1])->assertOk();
    expect($this->task->fresh()->status)->toBe('new');
    $this->actingAs($this->employee)->postJson(route('form-guides.academy'), ['step' => 6])->assertOk()->assertJson(['progress' => 6, 'complete' => true]);
    expect($this->task->fresh()->status)->toBe('done');
    $completed = $this->task->fresh()->completed_at;
    $this->postJson(route('form-guides.academy'), ['step' => 6])->assertOk();
    expect($this->task->fresh()->completed_at->equalTo($completed))->toBeTrue();
});
it('does not close the onboarding task by completing professional learning', function (): void {
    $this->post(route('learning.complete', ['instructions', 'first']))->assertRedirect();
    $this->post(route('learning.complete', ['instructions', 'second']))->assertRedirect();
    expect($this->task->fresh()->status)->toBe('new');
});
