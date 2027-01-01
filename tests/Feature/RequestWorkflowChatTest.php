<?php

use App\Models\RequestWorkflow;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    Schema::create('users', function (Blueprint $t) {
        $t->id(); $t->string('name'); $t->string('role'); $t->string('status'); $t->boolean('is_active'); $t->timestamps();
    });
    Schema::create('salary_questions', function (Blueprint $t) {
        $t->id(); $t->unsignedBigInteger('user_id'); $t->string('status'); $t->text('comment')->nullable(); $t->timestamps();
    });
    Schema::create('salary_question_decisions', function (Blueprint $t) {
        $t->id(); $t->unsignedBigInteger('salary_question_id'); $t->unsignedInteger('version'); $t->string('status');
    });
    (require database_path('migrations/2026_12_31_120000_create_request_workflows.php'))->up();
    (require database_path('migrations/2027_01_01_120000_add_request_group_tasks.php'))->up();
    Queue::fake();
    $make = function (string $role) {
        $id = DB::table('users')->insertGetId(['name' => $role, 'role' => $role, 'status' => 'approved', 'is_active' => true]);
        return User::findOrFail($id);
    };
    $this->manager = $make('admin');
    $this->employee = $make('cleaner');
    $this->other = $make('cleaner');
    $id = DB::table('salary_questions')->insertGetId(['user_id' => $this->employee->id, 'status' => 'pending', 'comment' => 'Question', 'created_at' => now(), 'updated_at' => now()]);
    $this->flow = RequestWorkflow::create(['kind' => 'salary', 'request_id' => $id,
        'employee_id' => $this->employee->id, 'responsible_id' => $this->manager->id, 'stage' => 'new', 'due_at' => now()->addDay()]);
});

afterEach(fn () => DB::purge('sqlite'));

it('sends and displays clarification and employee reply inline', function () {
    Livewire::actingAs($this->manager)->test('request-workflow-chat', ['workflowId' => $this->flow->id])
        ->set('body', 'Which shift?')->call('act', 'ask')->assertSet('body', '')->assertSee('Which shift?');
    expect($this->flow->fresh()->stage)->toBe('waiting_employee');
    Livewire::actingAs($this->employee)->test('request-workflow-chat', ['workflowId' => $this->flow->id])
        ->assertSee('Which shift?')->set('body', 'Friday')->call('act', 'reply')->assertSee('Friday');
    expect($this->flow->fresh()->stage)->toBe('waiting_admin');
});

it('rejects a different employee from opening the chat', function () {
    Livewire::actingAs($this->other)->test('request-workflow-chat', ['workflowId' => $this->flow->id])->assertForbidden();
});

it('sets one default responsible without changing existing requests or deadlines', function () {
    $service = app(\App\Services\Forms\RequestWorkflowService::class);
    $id = DB::table('users')->insertGetId(['name' => 'Replacement', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $service->configure($this->manager, 'salary', $this->manager->id, 48);
    $service->configureResponsibleForAll($this->manager, $id);

    expect(DB::table('request_workflow_settings')->count())->toBe(count(\App\Services\Forms\RequestLifecycle::TYPES))
        ->and(DB::table('request_workflow_settings')->where('responsible_id', $id)->count())->toBe(count(\App\Services\Forms\RequestLifecycle::TYPES))
        ->and((int) DB::table('request_workflow_settings')->where('kind', 'salary')->value('hours'))->toBe(48)
        ->and((int) $this->flow->fresh()->responsible_id)->toBe((int) $this->manager->id);
});

it('rejects non-admin configuration and inactive replacements', function () {
    $service = app(\App\Services\Forms\RequestWorkflowService::class);
    $id = DB::table('users')->insertGetId(['name' => 'Inactive', 'role' => 'admin', 'status' => 'approved', 'is_active' => false]);
    expect(fn () => $service->configureResponsibleForAll($this->employee, $this->manager->id))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class)
        ->and(fn () => $service->configureResponsibleForAll($this->manager, $id))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(DB::table('request_workflow_settings')->count())->toBe(0);
});

it('routes to the backup on an approved absence and keeps one owner', function () {
    $service = app(\App\Services\Forms\RequestWorkflowService::class);
    $id = DB::table('users')->insertGetId(['name' => 'Second', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $second = User::findOrFail($id);
    $service->configureResponsibleForAll($this->manager, $this->manager->id, $id);
    $calendar = $this->mock(\App\Services\Calendar\EmployeeWorkCalendarService::class);
    $calendar->shouldReceive('forEmployees')->andReturn(collect([
        $this->manager->id => collect([['state' => 'approved_absence']]),
        $id => collect([['state' => 'planned_work']]),
    ]));
    $this->flow->update(['responsible_id' => null]);
    $record = \App\Models\SalaryQuestion::findOrFail($this->flow->request_id);
    $flow = $service->sync('salary', $record);
    expect((int) $flow->responsible_id)->toBe($id)
        ->and($service->canView($flow, $second))->toBeTrue();
    $service->act($flow, $second, 'start');
    expect($flow->fresh()->stage)->toBe('working');
    expect(fn () => $service->act($flow, $this->manager, 'start'))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});

it('keeps new work unassigned when both reviewers are off', function () {
    $service = app(\App\Services\Forms\RequestWorkflowService::class);
    $id = DB::table('users')->insertGetId(['name' => 'Second', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $service->configureResponsibleForAll($this->manager, $this->manager->id, $id);
    $this->mock(\App\Services\Calendar\EmployeeWorkCalendarService::class)->shouldReceive('forEmployees')->andReturn(collect([
        $this->manager->id => collect([['state' => 'regular_day_off']]),
        $id => collect([['state' => 'approved_absence']]),
    ]));
    $this->flow->update(['responsible_id' => null]);
    $record = \App\Models\SalaryQuestion::findOrFail($this->flow->request_id);
    expect($service->sync('salary', $record)->responsible_id)->toBeNull();
});

it('sends one shift reminder for unclaimed group requests', function () {
    $service = app(\App\Services\Forms\RequestWorkflowService::class);
    $id = DB::table('users')->insertGetId(['name' => 'Second', 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $service->configureResponsibleForAll($this->manager, $this->manager->id, $id);
    $this->flow->update(['responsible_id' => null]);
    config(['request-groups.shift_end' => '17:00', 'request-groups.reminder_chat_id' => '-1001234567890',
        'request-groups.reminder_thread_id' => '123']);
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-30 16:15', 'Europe/Rome'));
    $this->mock(\App\Services\Telegram\TelegramBotService::class)
        ->shouldReceive('sendMessage')->once()->andReturn(123);
    $this->artisan('requests:remind-unclaimed')->assertSuccessful();
    $this->artisan('requests:remind-unclaimed')->assertSuccessful();
    expect(DB::table('request_group_reminders')->where('status', 'sent')->count())->toBe(1);
    $this->travelBack();
});
