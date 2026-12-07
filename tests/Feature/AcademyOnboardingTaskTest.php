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
    (require database_path('migrations/2026_11_29_180000_add_parent_id_to_instruction_categories_table.php'))->up();
    (require database_path('migrations/2026_04_27_033240_create_instructions_table.php'))->up();
    (require database_path('migrations/2026_11_15_000100_create_learning_lesson_progress_table.php'))->up();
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
    });
    (require database_path('migrations/2026_12_05_230000_add_academy_onboarding_task_flags.php'))->up();
    $this->employee = User::factory()->create(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->other = User::factory()->create(['role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->first = Instruction::create(['title' => 'Первый урок', 'slug' => 'first', 'status' => 'published', 'is_public' => true]);
    $this->second = Instruction::create(['title' => 'Второй урок', 'slug' => 'second', 'status' => 'published', 'is_public' => true]);
    $board = app(\App\Services\Tasks\DefaultTaskBoardService::class)->board();
    $this->task = Task::forceCreate(['task_room_id' => $board->task_room_id, 'task_board_id' => $board->id, 'assigned_to' => $this->employee->id, 'title' => 'Обучение', 'status' => 'new', 'is_academy_onboarding' => true]);
    $this->actingAs($this->employee);
});

it('blocks manually closing or deleting a mandatory learning task', function (): void {
    expect(fn () => $this->task->markAsDone())->toThrow(HttpException::class);
    expect(fn () => $this->task->fresh()->update(['status' => 'cancelled']))->toThrow(HttpException::class);
    expect(fn () => $this->task->fresh()->delete())->toThrow(HttpException::class);
    expect($this->task->fresh()->status)->toBe('new');
});

it('keeps the first task until all twelve stable guide lessons have been acknowledged in order', function (): void {
    $this->postJson(route('form-guides.academy'), ['lesson' => 'widgets'])->assertUnprocessable();
    $this->postJson(route('form-guides.seen'), ['guide_key' => AcademyOnboardingTask::GUIDE_PREFIX.'widgets'])->assertUnprocessable();
    for ($step = 1; $step < AcademyOnboardingTask::GUIDE_STEPS; $step++) {
        $this->postJson(route('form-guides.academy'), ['lesson' => AcademyOnboardingTask::GUIDE_IDS[$step - 1]])->assertOk()->assertJson(['progress' => $step, 'complete' => false]);
        expect($this->task->fresh()->status)->toBe('new');
    }
    $this->actingAs($this->other)->postJson(route('form-guides.academy'), ['lesson' => 'focus'])->assertOk();
    expect($this->task->fresh()->status)->toBe('new');
    $this->actingAs($this->employee)->postJson(route('form-guides.academy'), ['lesson' => 'widgets'])->assertOk()->assertJson(['progress' => 12, 'complete' => true]);
    expect($this->task->fresh()->status)->toBe('done');
    $completed = $this->task->fresh()->completed_at;
    $this->postJson(route('form-guides.academy'), ['lesson' => 'widgets'])->assertOk();
    expect($this->task->fresh()->completed_at->equalTo($completed))->toBeTrue();
});
it('does not close the onboarding task by completing professional learning', function (): void {
    $this->post(route('learning.complete', ['instructions', 'first']))->assertRedirect();
    $this->post(route('learning.complete', ['instructions', 'second']))->assertRedirect();
    expect($this->task->fresh()->status)->toBe('new');
});

it('assigns the guide to an existing admin once and closes it only after all steps', function (): void {
    $admin = User::factory()->create(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($admin);
    $service = app(AcademyOnboardingTask::class);
    $service->ensureFor($admin);
    $service->ensureFor($admin->fresh());
    $query = fn () => Task::query()->where('assigned_to', $admin->id)->where('is_academy_onboarding', true);
    expect($query()->count())->toBe(1);
    expect($query()->sole()->status)->toBe('new');
    for ($step = 1; $step <= AcademyOnboardingTask::GUIDE_STEPS; $step++) {
        $this->postJson(route('form-guides.academy'), ['lesson' => AcademyOnboardingTask::GUIDE_IDS[$step - 1]])->assertOk();
    }
    expect($query()->sole()->status)->toBe('done');
    $service->ensureFor($admin->fresh());
    expect($query()->count())->toBe(1);
});

it('requires explicit guide entry and shows practical gesture guidance', function (): void {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
    $guide = file_get_contents(resource_path('views/components/ui/guide.blade.php'));
    expect($layout)->toContain(':auto-start="false"')->toContain("'target' => 'academy-tasks'")->toContain('Свайп вправо');
    $engine = file_get_contents(resource_path('js/spotlight-guide.js'));
    expect($guide)->toContain('trisSpotlightGuide(@js($spotlightConfig))')->toContain('data-tris-academy-guide');
    expect($engine)->toContain('sessionStorage.removeItem(this.entryKey)')->toContain('!this.mandatory && config.autoStart');
    expect($engine)->toContain('this.showWithoutTarget()');
    $native = file_get_contents(public_path('js/tris-academy-guide.js'));
    $view = file_get_contents(resource_path('views/components/ui/academy-guide.blade.php'));
    $pulse = file_get_contents(resource_path('js/pulse/Pulse.vue'));
    expect($guide)->toContain("@include('components.ui.academy-guide')");
    expect($view)->toContain('data-guide-config')->toContain('data-guide-next')->toContain('<aside')->toContain('data-guide-title');
    expect($native)->toContain("u.searchParams.get('guide')==='1'")->toContain('location.assign(u.href)');
    expect($pulse)->toContain('data-tris-guide-launch')->toContain("task.url || '/home?guide=1'");
});

it('keeps guide lesson ids aligned with the route scenario and rejects legacy direct acknowledgements', function (): void {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
    expect(count(AcademyOnboardingTask::GUIDE_IDS))->toBe(AcademyOnboardingTask::GUIDE_STEPS);
    foreach (AcademyOnboardingTask::GUIDE_IDS as $id) expect($layout)->toContain("'id' => '".$id."'");
    $this->postJson(route('form-guides.seen'), ['guide_key' => AcademyOnboardingTask::LEGACY_GUIDE_PREFIX.'1'])->assertUnprocessable();
    $this->postJson(route('form-guides.academy'), ['lesson' => 'unknown'])->assertUnprocessable();
    $this->postJson(route('form-guides.academy'), ['step' => 1])->assertUnprocessable();
});

it('renders the live tour controls without copied screen illustrations', function (): void {
    $html = \Illuminate\Support\Facades\Blade::render(
        '<x-ui.guide mode="spotlight" guide-key="tris-academy-intro-v3" event-name="open-tris-guide" :mandatory="true" :auto-start="false" :steps="$steps" />',
        ['steps' => [['id' => 'focus', 'title' => 'Фокус', 'url' => route('page-home', [], false)]]]
    );
    expect($html)->toContain('data-guide-config')
        ->toContain('data-guide-entry-key')
        ->toContain('data-guide-title')
        ->toContain('data-guide-article')
        ->toContain('data-guide-close')
        ->toContain('#academy-release');
    $menu = file_get_contents(resource_path('views/components/⚡page-menu.blade.php'));
    expect($menu)->toContain('id="academy-release"');
});

it('remembers first-visit tips independently of mandatory onboarding progress and other users', function (): void {
    $key = 'tris-academy-page-v1-cleaner-search';
    $this->postJson(route('form-guides.seen'), ['guide_key' => $key])->assertOk()->assertJson(['ok' => true]);
    expect(\App\Models\UserFormGuide::query()->where('user_id', $this->employee->id)->where('form_key', $key)->whereNotNull('seen_at')->exists())->toBeTrue();
    expect(\App\Models\UserFormGuide::query()->where('user_id', $this->other->id)->where('form_key', $key)->exists())->toBeFalse();
    expect(app(AcademyOnboardingTask::class)->guideProgress($this->employee))->toBe(0);
    expect($this->task->fresh()->status)->toBe('new');
});

it('opens real routes and native dock controls independently of contextual page hints', function (): void {
    $native = file_get_contents(public_path('js/tris-academy-guide.js'));
    $view = file_get_contents(resource_path('views/components/ui/academy-guide.blade.php'));
    $context = file_get_contents(resource_path('views/components/ui/academy-page-hint.blade.php'));
    expect($native)->toContain('navigateTo(step,current)')
        ->toContain('guide-step-target')
        ->toContain('tris:guide-quick-open')
        ->toContain("syncPageHint('search')")
        ->not->toContain('host.showModal()');
    expect($view)->not->toContain('data-story-slide')->not->toContain('tris-story-art');
    expect(file_get_contents(resource_path('js/dock-quick-actions.js')))->toContain('open(link, false, true)');
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
    expect($layout)->toContain('&& !$rolePreview->isActive() && request()->routeIs');
    expect($context)->toContain('tris-academy-page-v1-')->toContain("'trigger' => 'search'")
        ->toContain('page-applications')->toContain('page-checks');
});

it('keeps the original release article and its illustration accessible from the introduction', function (): void {
    $menu = file_get_contents(resource_path('views/components/⚡page-menu.blade.php'));
    $guide = file_get_contents(resource_path('views/components/ui/academy-guide.blade.php'));
    expect($menu)->toContain('id="academy-release"')->toContain('TRIS Academy 1.0!')->not->toContain('tris-release-editorial')
        ->toContain("is_file(public_path('images/releases/academy-1.0-widget.webp'))");
    expect($guide)->toContain('#academy-release')->toContain('data-guide-article')->toContain('data-guide-title');
});
