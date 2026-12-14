<?php

use App\Jobs\SendTelegramNotificationJob;
use App\Models\CalendarEvent;
use App\Models\DayOffRequest;
use App\Models\User;
use App\Services\Calendar\CalendarEventsService;
use App\Services\Forms\DayOffRequestTelegramService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    Schema::dropIfExists('day_off_request_days');
    Schema::dropIfExists('day_off_requests');
    Schema::dropIfExists('vacation_request_days');
    Schema::dropIfExists('vacation_requests');
    Schema::dropIfExists('activity_log');
    Schema::dropIfExists('calendar_events');
    Schema::dropIfExists('employee_calendar_adjustments');
    Schema::dropIfExists('employee_work_schedule_versions');
    Schema::dropIfExists('users');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name')->nullable();
        $table->boolean('dip')->default(false);
        $table->boolean('is_active')->default(true);
        $table->date('birthday')->nullable();
        $table->date('work_started_at')->nullable();
        $table->string('role')->default('cleaner');
        $table->string('status')->default('approved');
        $table->json('weekend_days')->nullable();
        $table->timestamps();
    });

    (require database_path('migrations/2026_11_04_160000_create_employee_work_schedule_versions_table.php'))->up();
    (require database_path('migrations/2026_11_04_160001_create_employee_calendar_adjustments_table.php'))->up();

    Schema::create('calendar_events', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->string('type');
        $table->string('title');
        $table->text('description')->nullable();
        $table->date('start_date');
        $table->date('end_date')->nullable();
        $table->string('repeat_type')->default('none');
        $table->date('repeat_until')->nullable();
        $table->boolean('is_active')->default(true);
        $table->unsignedInteger('priority')->default(0);
        $table->timestamps();
    });

    Schema::create('day_off_request_days', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('day_off_request_id')->nullable();
        $table->unsignedBigInteger('user_id');
        $table->date('date');
        $table->string('status')->default('pending');
        $table->timestamps();
    });

    Schema::create('day_off_requests', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->text('reason');
        $table->string('status')->default('pending');
        $table->text('admin_comment')->nullable();
        $table->timestamp('submitted_at')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->unsignedBigInteger('reviewed_by')->nullable();
        $table->timestamp('notified_at')->nullable();
        $table->timestamps();
    });

    Schema::create('vacation_requests', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->date('start_date')->nullable();
        $table->date('end_date')->nullable();
        $table->unsignedInteger('days_count')->default(0);
        $table->text('reason')->nullable();
        $table->string('status')->default('pending');
        $table->timestamps();
    });

    Schema::create('vacation_request_days', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('vacation_request_id');
        $table->unsignedBigInteger('user_id')->nullable();
        $table->date('date');
        $table->string('status')->default('pending');
        $table->timestamps();
    });

    Schema::create('activity_log', function (Blueprint $table) {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->string('subject_type')->nullable();
        $table->unsignedBigInteger('subject_id')->nullable();
        $table->string('causer_type')->nullable();
        $table->unsignedBigInteger('causer_id')->nullable();
        $table->json('properties')->nullable();
        $table->string('event')->nullable();
        $table->uuid('batch_uuid')->nullable();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('day_off_request_days');
    Schema::dropIfExists('day_off_requests');
    Schema::dropIfExists('vacation_request_days');
    Schema::dropIfExists('vacation_requests');
    Schema::dropIfExists('activity_log');
    Schema::dropIfExists('calendar_events');
    Schema::dropIfExists('employee_calendar_adjustments');
    Schema::dropIfExists('employee_work_schedule_versions');
    Schema::dropIfExists('users');
});

function dayOffTestUser(): User
{
    $user = new User;
    $user->setAttribute('id', 1001);
    $user->setAttribute('work_started_at', '2025-01-01');
    $user->setAttribute('weekend_days', []);

    return $user;
}

it('does not restore abandoned session dates into a new DayOff form and keeps current dates after validation errors', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());
    $this->withSession(['day_off_request_draft_1001' => [
        'ranges' => [['start' => '2026-07-20', 'end' => '2026-07-20']],
        'comment' => 'Old abandoned reason',
        'draftStartDate' => null,
        'month' => '2026-07-01',
    ]]);

    Livewire::test('forms.page-weekend')
        ->assertSet('ranges', [])
        ->call('selectDate', '2026-08-25')
        ->set('comment', '')
        ->call('submit')
        ->assertHasErrors('comment')
        ->assertSet('ranges', [['start' => '2026-08-25', 'end' => '2026-08-25']]);
});

it('rejects a past DayOff date submitted directly to the server', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());

    Livewire::test('forms.page-weekend')
        ->set('ranges', [['start' => '2026-07-27', 'end' => '2026-07-27']])
        ->set('comment', 'Причина достаточно подробная')
        ->call('submit')
        ->assertHasErrors('ranges');

    expect(DayOffRequest::query()->count())->toBe(0);
});

it('does not restore abandoned session dates into a new Vacation form and preserves current dates on validation errors', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());
    $this->withSession(['vacation_request_draft_1001' => [
        'draftStartDate' => '2026-07-20',
        'draftEndDate' => '2026-07-24',
        'comment' => 'Old abandoned reason',
        'month' => '2026-07-01',
    ]]);

    Livewire::test('forms.page-vacation')
        ->assertSet('draftStartDate', null)
        ->assertSet('draftEndDate', null)
        ->set('draftStartDate', '2026-08-10')
        ->set('draftEndDate', '2026-08-12')
        ->set('comment', '')
        ->call('submit')
        ->assertHasErrors('comment')
        ->assertSet('draftStartDate', '2026-08-10')
        ->assertSet('draftEndDate', '2026-08-12');
});

it('rejects a past Vacation date submitted directly to the server', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());

    Livewire::test('forms.page-vacation')
        ->set('draftStartDate', '2026-07-27')
        ->set('draftEndDate', '2026-07-28')
        ->set('comment', 'Причина достаточно подробная')
        ->call('submit')
        ->assertHasErrors('draftStartDate');

    expect(DB::table('vacation_requests')->count())->toBe(0)
        ->and(DB::table('vacation_request_days')->count())->toBe(0);
});

it('expands active peak events and ignores inactive or non-peak events', function () {
    CalendarEvent::create([
        'type' => CalendarEvent::TYPE_PEAK,
        'title' => 'Peak range',
        'start_date' => '2026-08-25',
        'end_date' => '2026-08-26',
        'repeat_type' => CalendarEvent::REPEAT_NONE,
        'is_active' => true,
    ]);

    CalendarEvent::create([
        'type' => CalendarEvent::TYPE_PEAK,
        'title' => 'Inactive peak',
        'start_date' => '2026-08-27',
        'repeat_type' => CalendarEvent::REPEAT_NONE,
        'is_active' => false,
    ]);

    CalendarEvent::create([
        'type' => CalendarEvent::TYPE_WORKFLOW,
        'title' => 'Workflow',
        'start_date' => '2026-08-28',
        'repeat_type' => CalendarEvent::REPEAT_NONE,
        'is_active' => true,
    ]);

    $service = app(CalendarEventsService::class);

    expect($service->getPeakDatesForRange(
        now()->setDate(2026, 8, 24),
        now()->setDate(2026, 8, 29),
    )->all())->toBe(['2026-08-25', '2026-08-26']);
    expect($service->isPeakDay(now()->setDate(2026, 8, 25)))->toBeTrue();
    expect($service->isPeakDay(now()->setDate(2026, 8, 27)))->toBeFalse();
});

it('does not add a peak date when a user selects it', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());

    CalendarEvent::create([
        'type' => CalendarEvent::TYPE_PEAK,
        'title' => 'Peak day',
        'start_date' => '2026-08-25',
        'repeat_type' => CalendarEvent::REPEAT_NONE,
        'is_active' => true,
    ]);

    Livewire::test('forms.page-weekend')
        ->call('selectDate', '2026-08-25')
        ->assertSet('ranges', [])
        ->assertSet('peakModalOpen', true)
        ->assertSet('peakModalDate', '25.08.2026');
});

it('keeps separate calendar clicks in one draft without submitting and lets a selected date be removed', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());

    Livewire::test('forms.page-weekend')
        ->call('selectDate', '2026-08-25')
        ->call('selectDate', '2026-08-27')
        ->assertSet('ranges', [
            ['start' => '2026-08-25', 'end' => '2026-08-25'],
            ['start' => '2026-08-27', 'end' => '2026-08-27'],
        ])
        ->call('selectDate', '2026-08-25')
        ->assertSet('ranges', [['start' => '2026-08-27', 'end' => '2026-08-27']])
        ->assertDontSee('data-guide-target="selected-dates"', false);

    expect(DayOffRequest::query()->count())->toBe(0);
});

it('rejects a peak date in a direct range submission', function () {
    $this->actingAs(dayOffTestUser());

    CalendarEvent::create([
        'type' => CalendarEvent::TYPE_PEAK,
        'title' => 'Peak day',
        'start_date' => '2026-08-26',
        'repeat_type' => CalendarEvent::REPEAT_NONE,
        'is_active' => true,
    ]);

    Livewire::test('forms.page-weekend')
        ->set('ranges', [[
            'start' => '2026-08-25',
            'end' => '2026-08-27',
        ]])
        ->set('comment', 'Проверка запрета пикового дня')
        ->call('submit')
        ->assertHasErrors('ranges')
        ->assertSet('successSheetOpen', false);
});

it('selects mandatory workdays and shows an advisory warning', function (string $date) {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());

    Livewire::test('forms.page-weekend')
        ->call('selectDate', $date)
        ->assertSet('ranges', [['start' => $date, 'end' => $date]])
        ->assertSet('policyModalOpen', true)
        ->assertSet('policyModalDate', Carbon::parse($date)->format('d.m.Y'))
        ->call('closePolicyModal')
        ->assertSet('policyModalOpen', false);

    expect(DayOffRequest::query()->count())->toBe(0);
})->with(['2026-08-23', '2026-08-24']);

it('submits mandatory workdays through the ordinary request approval workflow', function (string $date) {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    Http::fake();
    Queue::fake();
    DB::table('users')->insert(['id' => 1001, 'name' => 'Cleaner', 'is_active' => true, 'dip' => false, 'work_started_at' => '2025-01-01', 'weekend_days' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs(User::findOrFail(1001));

    Livewire::test('forms.page-weekend')
        ->call('selectDate', $date)
        ->call('closePolicyModal')
        ->set('comment', 'Проверка обязательного рабочего дня')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('successSheetOpen', true);

    expect(DB::table('day_off_requests')->count())->toBe(1)
        ->and(DB::table('day_off_requests')->value('status'))->toBe('pending')
        ->and(Carbon::parse(DB::table('day_off_request_days')->value('date'))->toDateString())->toBe($date);
})->with(['2026-08-23', '2026-08-24']);

it('allows vacation periods to include Sunday and Monday and clears only selected dates', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());

    Livewire::test('forms.page-vacation')
        ->call('selectDate', '2026-08-22')
        ->assertSet('draftEndDate', null)
        ->assertSee('Выберите окончание')
        ->call('selectDate', '2026-08-24')
        ->assertSet('draftStartDate', '2026-08-22')
        ->assertSet('draftEndDate', '2026-08-24')
        ->assertSee('3 дня')
        ->set('comment', 'Причина отпуска')
        ->call('clearSelectedDates')
        ->assertSet('draftStartDate', null)
        ->assertSet('draftEndDate', null)
        ->assertSet('comment', 'Причина отпуска');
});

it('creates an ordinary day off after selecting the date and providing a reason', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    Http::fake();
    Queue::fake();
    DB::table('users')->insert(['id' => 1001, 'name' => 'Cleaner', 'is_active' => true, 'dip' => false, 'work_started_at' => '2025-01-01', 'weekend_days' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs(User::findOrFail(1001));

    Livewire::test('forms.page-weekend')
        ->call('selectDate', '2026-08-25')
        ->set('comment', 'Проверка обычной заявки')
        ->call('submit')
        ->assertSet('successSheetOpen', true);

    expect(DB::table('day_off_requests')->count())->toBe(1)
        ->and(DB::table('day_off_request_days')->count())->toBe(1)
        ->and(Carbon::parse(DB::table('day_off_request_days')->value('date'))->toDateString())->toBe('2026-08-25');

    Queue::assertPushed(SendTelegramNotificationJob::class, fn (SendTelegramNotificationJob $job): bool => $job->serviceClass === DayOffRequestTelegramService::class
        && $job->method === 'sendCreated'
        && $job->modelClass === DayOffRequest::class
        && $job->modelId === (int) DB::table('day_off_requests')->value('id')
    );
});

it('adds only approved dates from a partially approved request to the calendar', function () {
    $employeeId = DB::table('users')->insertGetId([
        'name' => 'Cleaner',
        'is_active' => true,
        'dip' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $request = DayOffRequest::create([
        'user_id' => $employeeId,
        'reason' => 'Частично согласованные даты',
        'status' => 'partially_approved',
    ]);
    DB::table('day_off_request_days')->insert([
        [
            'day_off_request_id' => $request->id,
            'user_id' => $employeeId,
            'date' => '2026-08-23',
            'status' => 'approved',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'day_off_request_id' => $request->id,
            'user_id' => $employeeId,
            'date' => '2026-08-24',
            'status' => 'rejected',
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $calendar = app(CalendarEventsService::class);
    $approvedDate = Carbon::parse('2026-08-23', config('app.timezone'));
    $rejectedDate = Carbon::parse('2026-08-24', config('app.timezone'));

    expect($calendar->getEventsForDay($approvedDate, 'vacation'))->toHaveCount(1)
        ->and($calendar->getEventsForDay($rejectedDate, 'vacation'))->toBeEmpty();
});

it('restores valid future day-off dates but removes newly unavailable dates', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());
    $this->withSession(['day_off_request_draft_1001' => [
        'ranges' => [
            ['start' => '2026-08-04', 'end' => '2026-08-04'],
            ['start' => '2026-08-03', 'end' => '2026-08-03'],
            ['start' => '2026-07-28', 'end' => '2026-07-28'],
        ],
        'comment' => 'Нужен выходной',
        'month' => '2026-08-01',
    ]]);
    Livewire::test('forms.page-weekend')
        ->assertSet('ranges', [
            ['start' => '2026-08-04', 'end' => '2026-08-04'],
            ['start' => '2026-08-03', 'end' => '2026-08-03'],
        ])
        ->assertSet('comment', 'Нужен выходной');
    expect(DB::table('day_off_requests')->count())->toBe(0);
});

it('restores a future vacation range without submitting it', function () {
    $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Europe/Rome'));
    $this->actingAs(dayOffTestUser());
    $this->withSession(['vacation_request_draft_1001' => [
        'draftStartDate' => '2026-08-22',
        'draftEndDate' => '2026-08-24',
        'comment' => 'Семейный отпуск',
        'month' => '2026-08-01',
    ]]);
    Livewire::test('forms.page-vacation')
        ->assertSet('draftStartDate', '2026-08-22')
        ->assertSet('draftEndDate', '2026-08-24')
        ->assertSet('comment', 'Семейный отпуск');
    expect(DB::table('vacation_requests')->count())->toBe(0);
});
