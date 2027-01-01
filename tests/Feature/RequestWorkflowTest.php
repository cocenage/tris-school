<?php

use App\Jobs\NotifyRequestWorkflow;
use App\Models\RequestWorkflow;
use App\Models\SalaryQuestion;
use App\Models\User;
use App\Services\Forms\RequestWorkflowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->timestamps();
    });
    Schema::create('salary_questions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('status');
        $table->text('comment')->nullable();
        $table->unsignedBigInteger('reviewed_by')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->timestamps();
    });
    Schema::create('salary_question_decisions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('salary_question_id');
        $table->unsignedInteger('version');
        $table->string('status');
    });
    (require database_path('migrations/2026_12_31_120000_create_request_workflows.php'))->up();
    Queue::fake();
    $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
});

afterEach(function () {
    $this->travelBack();
    DB::purge('sqlite');
});

function workflowUser(string $role): User
{
    $id = DB::table('users')->insertGetId(['name' => $role, 'role' => $role, 'status' => 'approved', 'is_active' => true]);
    return User::findOrFail($id);
}

it('preserves the original deadline and transfers the next action on each clarification', function () {
    $manager = workflowUser('admin');
    $employee = workflowUser('cleaner');
    $service = app(RequestWorkflowService::class);
    $service->configure($manager, 'salary', $manager->id, 24);
    $this->mock(\App\Services\Calendar\EmployeeWorkCalendarService::class)->shouldReceive('forEmployees')
        ->andReturn(collect([$manager->id => collect([['state' => 'planned_work']])]));
    $record = SalaryQuestion::create(['user_id' => $employee->id, 'status' => 'pending', 'comment' => 'Question']);
    $flow = RequestWorkflow::sole();
    expect($flow->nextActorId())->toBe($manager->id);
    $deadline = $flow->due_at->toIso8601String();
    $this->travel(2)->hours();
    $service->act($flow, $manager, 'start');
    expect($flow->fresh()->due_at->toIso8601String())->toBe($deadline);
    $service->act($flow, $manager, 'ask', 'Which date?');
    expect($flow->fresh()->nextActorId())->toBe($employee->id)
        ->and($flow->fresh()->stage)->toBe('waiting_employee');
    $this->travel(3)->hours();
    $service->act($flow, $employee, 'reply', 'December 10');
    expect($flow->fresh()->nextActorId())->toBe($manager->id)
        ->and($flow->fresh()->due_at->toIso8601String())->toBe(now()->addHours(24)->toIso8601String())
        ->and($flow->events()->pluck('type')->all())->toBe(['submitted', 'start', 'ask', 'reply']);
    $record->update(['status' => 'approved', 'reviewed_by' => $manager->id, 'reviewed_at' => now()]);
    expect($flow->fresh()->stage)->toBe('closed')
        ->and($flow->fresh()->nextActorId())->toBeNull()
        ->and($flow->events()->pluck('type')->last())->toBe('decision');
});

it('does not expose the thread to other employees', function () {
    $manager = workflowUser('admin');
    $employee = workflowUser('cleaner');
    $other = workflowUser('cleaner');
    $service = app(RequestWorkflowService::class);
    $service->configure($manager, 'salary', $manager->id, 24);
    $this->mock(\App\Services\Calendar\EmployeeWorkCalendarService::class)->shouldReceive('forEmployees')
        ->andReturn(collect([$manager->id => collect([['state' => 'planned_work']])]));
    SalaryQuestion::create(['user_id' => $employee->id, 'status' => 'pending']);
    expect($service->canView(RequestWorkflow::sole(), $other))->toBeFalse();
    $service->act(RequestWorkflow::sole(), $other, 'reply', 'Not my request');
})->throws(\Symfony\Component\HttpKernel\Exception\HttpException::class);

it('records overdue actions once and changes the deadline only when the participant changes', function () {
    $manager = workflowUser('admin');
    $employee = workflowUser('cleaner');
    $service = app(RequestWorkflowService::class);
    $service->configure($manager, 'salary', $manager->id, 24);
    $this->mock(\App\Services\Calendar\EmployeeWorkCalendarService::class)->shouldReceive('forEmployees')
        ->andReturn(collect([$manager->id => collect([['state' => 'planned_work']])]));
    $record = SalaryQuestion::create(['user_id' => $employee->id, 'status' => 'pending']);
    $flow = RequestWorkflow::sole();
    $this->travel(25)->hours();
    $service->checkDeadline($flow);
    $service->checkDeadline($flow);
    expect($flow->fresh()->overdue_at)->not->toBeNull()
        ->and($flow->events()->where('type', 'overdue')->count())->toBe(1);
    $service->act($flow, $manager, 'start');
    $service->act($flow, $manager, 'ask', 'More details');
    expect($flow->fresh()->overdue_at)->toBeNull()
        ->and($flow->fresh()->nextActorId())->toBe($employee->id);
    $this->travel(25)->hours();
    $service->checkDeadline($flow);
    expect($flow->events()->where('type', 'overdue')->count())->toBe(2);
    $service->assertReviewAllowed('salary', $record, $manager);
})->throws(\Symfony\Component\HttpKernel\Exception\HttpException::class);

it('names request actions for the current participant', function () {
    $titles = [
        'inventory' => 'Рассмотреть заявку на инвентарь',
        'salary' => 'Ответить на вопрос о зарплате',
        'day_off' => 'Рассмотреть заявку на выходной',
        'vacation' => 'Рассмотреть заявку на отпуск',
        'schedule' => 'Ответить на вопрос о графике',
        'feedback' => 'Ответить на обращение',
    ];
    foreach ($titles as $kind => $title) {
        $flow = new RequestWorkflow(['kind' => $kind, 'stage' => 'new', 'employee_id' => 10]);
        expect($flow->plannerTitle(20))->toBe($title);
        $flow->stage = 'waiting_employee';
        expect($flow->plannerTitle(10))->toStartWith('Уточнить');
        expect($flow->plannerTitle(20))->toMatch('/^(Ждём|Обращение ждёт)/u');
    }
});
