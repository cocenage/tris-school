<?php

use App\Models\User;
use App\Services\Calendar\WeeklyDaysOffDigestService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    weeklyDigestDropTables();

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('role');
        $table->string('status');
        $table->boolean('is_active');
        $table->date('work_started_at')->nullable();
        $table->json('weekend_days')->nullable();
        $table->timestamps();
    });

    (require database_path('migrations/2026_11_09_090000_add_residence_zone_to_users_table.php'))->up();
    (require database_path('migrations/2026_11_04_160000_create_employee_work_schedule_versions_table.php'))->up();
    (require database_path('migrations/2026_11_04_160001_create_employee_calendar_adjustments_table.php'))->up();

    Schema::create('day_off_requests', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id');
        $table->string('status');
        $table->text('reason')->nullable();
        $table->timestamps();
    });

    Schema::create('day_off_request_days', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('day_off_request_id');
        $table->foreignId('user_id');
        $table->date('date');
        $table->string('status');
        $table->text('admin_comment')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->foreignId('reviewed_by')->nullable();
        $table->timestamps();
    });

    Schema::create('vacation_requests', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id');
        $table->date('start_date')->nullable();
        $table->date('end_date')->nullable();
        $table->unsignedInteger('days_count')->nullable();
        $table->text('reason')->nullable();
        $table->string('status');
        $table->text('admin_comment')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->foreignId('reviewed_by')->nullable();
        $table->timestamps();
    });

    Schema::create('vacation_request_days', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('vacation_request_id');
        $table->foreignId('user_id');
        $table->date('date');
        $table->string('status');
        $table->text('admin_comment')->nullable();
        $table->timestamp('reviewed_at')->nullable();
        $table->foreignId('reviewed_by')->nullable();
        $table->timestamps();
    });

    (require database_path('migrations/2026_10_21_000000_create_telegram_outbound_operations_table.php'))->up();
    (require database_path('migrations/2026_11_01_000000_create_telegram_outbound_operation_events_table.php'))->up();
});

afterEach(function (): void {
    weeklyDigestDropTables();
    Carbon::setTestNow();
});

it('builds dated days off from the employee calendar and hides personal comments', function (): void {
    $cleaner = weeklyDigestAddStaff('Тестовый клинер А', 'cleaner', zone: 2);
    weeklyDigestAddStaff('Тестовый клинер Б', 'cleaner', weekends: [3]);
    weeklyDigestAddStaff('Тестовый супервайзер А', 'supervisor', weekends: [4]);
    $supervisor = weeklyDigestAddStaff('Тестовый супервайзер Б', 'supervisor');
    $admin = weeklyDigestAddStaff('Тестовый администратор', 'admin');

    weeklyDigestAddDayOff($cleaner, '2026-11-10');
    weeklyDigestAddPartialVacation($admin, ['2026-11-14' => 'approved', '2026-11-15' => 'pending']);
    weeklyDigestAddShiftTransfer($supervisor, '2026-11-12', '2026-11-13');

    $digest = app(WeeklyDaysOffDigestService::class)->build('2026-11-11');
    $text = app(WeeklyDaysOffDigestService::class)->render($digest);
    $sunday = collect($digest['days'])->last();

    expect($cleaner->fresh()->residence_zone)->toBe(2)
        ->and($digest['week_start']->toDateString())->toBe('2026-11-09')
        ->and($digest['days'])->toHaveCount(7)
        ->and($text)->toContain('ПОНЕДЕЛЬНИК · 09.11.2026', 'ВОСКРЕСЕНЬЕ · 15.11.2026')
        ->and($text)->toContain('1️⃣ 2 · Тестовый клинер А')
        ->and($text)->toContain('1️⃣ — · Тестовый клинер Б')
        ->and($text)->toContain('💤 SPV: Тестовый супервайзер А — выходной')
        ->and($text)->toContain('💤 SPV: Тестовый супервайзер Б — выходной')
        ->and($text)->toContain('🌴 Администратор: Тестовый администратор — отпуск')
        ->and($sunday['role_absences'])->toBeEmpty()
        ->and($text)->not->toContain('ЛИЧНЫЙ КОММЕНТАРИЙ', 'КОММЕНТАРИЙ АДМИНА')
        ->and($text)->not->toContain('ЛИЧНЫЙ КОММЕНТАРИЙ ОТПУСКА');
});

it('shows every active role roster and marks duty assignments as unavailable when no source exists', function (): void {
    weeklyDigestAddStaff('Клинер roster', 'cleaner');
    weeklyDigestAddStaff('Супервайзер roster', 'supervisor');
    weeklyDigestAddStaff('Администратор roster', 'admin');
    DB::table('users')->insert([
        'name' => 'Неактивный тестовый сотрудник', 'role' => 'cleaner', 'status' => 'approved',
        'is_active' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $text = app(WeeklyDaysOffDigestService::class)->render(
        app(WeeklyDaysOffDigestService::class)->build('2026-11-09'),
    );

    expect($text)->toContain(
        '👔 Супервайзеры · 1', 'Супервайзер roster',
        '📞 Дежурные', 'Источник назначений дежурств не подключён',
        '🛡 Администраторы · 1', 'Администратор roster',
        '🧹 Клинеры · 1', 'Клинер roster',
    )->not->toContain('Неактивный тестовый сотрудник');
});

it('does not claim that everyone works when an active employee schedule is unknown', function (): void {
    $userId = DB::table('users')->insertGetId([
        'name' => 'Сотрудник без графика',
        'role' => 'cleaner',
        'status' => 'approved',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $text = app(WeeklyDaysOffDigestService::class)->render(
        app(WeeklyDaysOffDigestService::class)->build('2026-11-09'),
    );

    expect($userId)->toBeGreaterThan(0)
        ->and($text)->toContain('Графики не подтверждены')
        ->and($text)->not->toContain('✅ Все работают.');
});

it('stores the residence zone as an optional integer on the employee record', function (): void {
    expect(Schema::hasColumn('users', 'residence_zone'))->toBeTrue();

    $employee = weeklyDigestAddStaff('Zone test', 'cleaner', zone: 6);

    expect($employee->fresh()->residence_zone)->toBe(6)
        ->and(weeklyDigestAddStaff('Unknown zone', 'cleaner')->fresh()->residence_zone)->toBeNull();
});

it('keeps preview read-only', function (): void {
    weeklyDigestAddStaff('Preview staff', 'cleaner');

    $exitCode = Artisan::call('telegram:weekly-days-off-preview', ['--date' => '2026-11-09']);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('09.11.2026', '15.11.2026')
        ->and(DB::table('telegram_outbound_operations')->count())->toBe(0)
        ->and(DB::table('telegram_outbound_operation_events')->count())->toBe(0);
});

it('keeps scheduled delivery disabled until its feature flag is enabled', function (): void {
    weeklyDigestAddStaff('Disabled delivery fixture', 'cleaner');
    config(['services.telegram.weekly_days_off_enabled' => false]);
    Http::fake();

    expect(Artisan::call('telegram:weekly-days-off-send'))->toBe(1)
        ->and(Http::recorded())->toHaveCount(0)
        ->and(DB::table('telegram_outbound_operations')->count())->toBe(0);
});

it('sends the next week once and keeps the outbound operation free of message content', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-11-08 08:00:00', 'Europe/Rome'));
    weeklyDigestAddStaff('Private test name', 'cleaner');

    config([
        'services.telegram.weekly_days_off_enabled' => true,
        'services.telegram.weekly_days_off_chat_id' => 'test-chat',
        'services.telegram.weekly_days_off_thread_id' => null,
        'services.telegram.bot_token' => 'TEST_TOKEN',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response([
            'ok' => true,
            'result' => ['message_id' => 551],
        ]),
    ]);

    expect(Artisan::call('telegram:weekly-days-off-send'))->toBe(0);

    $operation = DB::table('telegram_outbound_operations')->first();
    $storedOperationAndEvents = json_encode([
        'operation' => $operation,
        'events' => DB::table('telegram_outbound_operation_events')->get(),
    ], JSON_THROW_ON_ERROR);
    expect($operation)->not->toBeNull()
        ->and($operation->operation_key)->toBe('calendar:weekly-days-off:2026-11-09')
        ->and($operation->status)->toBe('sent')
        ->and($operation->telegram_message_id)->toBe(551)
        ->and(Http::recorded())->toHaveCount(1);

    Artisan::call('telegram:weekly-days-off-send');

    expect(Http::recorded())->toHaveCount(1)
        ->and($storedOperationAndEvents)->not->toContain(
            'Private test name', 'TEST_TOKEN', '📅 TRIS', 'ЛИЧНЫЙ КОММЕНТАРИЙ',
        );
});

it('does not retry a Telegram rejection as a second weekly message', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-11-08 08:00:00', 'Europe/Rome'));
    weeklyDigestAddStaff('Rejected delivery fixture', 'cleaner');

    config([
        'services.telegram.weekly_days_off_enabled' => true,
        'services.telegram.weekly_days_off_chat_id' => 'test-chat',
        'services.telegram.weekly_days_off_thread_id' => null,
        'services.telegram.bot_token' => 'TEST_TOKEN',
    ]);

    Http::fake([
        'https://api.telegram.org/*' => Http::response([
            'ok' => false,
            'error_code' => 500,
            'description' => 'Rejected private test text',
        ], 500),
    ]);

    expect(Artisan::call('telegram:weekly-days-off-send'))->toBe(1)
        ->and(DB::table('telegram_outbound_operations')->value('status'))->toBe('failed');

    expect(Artisan::call('telegram:weekly-days-off-send'))->toBe(0)
        ->and(Http::recorded())->toHaveCount(1)
        ->and(json_encode(DB::table('telegram_outbound_operation_events')->get(), JSON_THROW_ON_ERROR))
        ->not->toContain('Rejected private test text', 'TEST_TOKEN');
});

function weeklyDigestDropTables(): void
{
    foreach ([
        'telegram_outbound_operation_events',
        'telegram_outbound_operations',
        'vacation_request_days',
        'vacation_requests',
        'day_off_request_days',
        'day_off_requests',
        'employee_calendar_adjustments',
        'employee_work_schedule_versions',
        'users',
    ] as $table) {
        Schema::dropIfExists($table);
    }
}

function weeklyDigestAddStaff(string $name, string $role, array $weekends = [], ?int $zone = null): User
{
    $id = DB::table('users')->insertGetId([
        'name' => $name,
        'role' => $role,
        'status' => 'approved',
        'is_active' => true,
        'work_started_at' => '2020-01-01',
        'weekend_days' => json_encode($weekends, JSON_THROW_ON_ERROR),
        'residence_zone' => $zone,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('employee_work_schedule_versions')->insert([
        'user_id' => $id,
        'effective_from' => '2020-01-01',
        'version_type' => 'activation_snapshot',
        'employment_start_date' => '2020-01-01',
        'weekend_days' => json_encode($weekends, JSON_THROW_ON_ERROR),
        'new_values' => json_encode(['weekend_days' => $weekends], JSON_THROW_ON_ERROR),
        'reason' => 'test fixture',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return User::query()->findOrFail($id);
}

function weeklyDigestAddDayOff(User $user, string $date): void
{
    $requestId = DB::table('day_off_requests')->insertGetId([
        'user_id' => $user->id,
        'status' => 'approved',
        'reason' => 'ЛИЧНЫЙ КОММЕНТАРИЙ — fixture only',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('day_off_request_days')->insert([
        'day_off_request_id' => $requestId,
        'user_id' => $user->id,
        'date' => $date,
        'status' => 'approved',
        'admin_comment' => 'КОММЕНТАРИЙ АДМИНА — fixture only',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function weeklyDigestAddPartialVacation(User $user, array $dateStatuses): void
{
    $requestId = DB::table('vacation_requests')->insertGetId([
        'user_id' => $user->id,
        'start_date' => min(array_keys($dateStatuses)),
        'end_date' => max(array_keys($dateStatuses)),
        'days_count' => count($dateStatuses),
        'reason' => 'ЛИЧНЫЙ КОММЕНТАРИЙ ОТПУСКА — fixture only',
        'status' => 'partially_approved',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ($dateStatuses as $date => $status) {
        DB::table('vacation_request_days')->insert([
            'vacation_request_id' => $requestId,
            'user_id' => $user->id,
            'date' => $date,
            'status' => $status,
            'admin_comment' => 'КОММЕНТАРИЙ АДМИНА — fixture only',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

function weeklyDigestAddShiftTransfer(User $user, string $from, string $replacement): void
{
    DB::table('employee_calendar_adjustments')->insert([
        'user_id' => $user->id,
        'starts_on' => $from,
        'operation' => 'shift_transfer',
        'category' => 'day_off',
        'new_state' => json_encode(['replacement_state' => 'regular_day_off'], JSON_THROW_ON_ERROR),
        'replacement_date' => $replacement,
        'reason' => 'PERSONAL TRANSFER COMMENT — fixture only',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}
