<?php

use App\Models\User;
use App\Services\RolePreviewContext;
use App\Services\ShiftCloseService;
use App\Services\Tasks\DailyTaskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

it('separates form executors from subject scope and snapshots the evening report roster', function () {
    $original = config('database.default');
    config([
        'database.connections.daily_scope_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.default' => 'daily_scope_test',
    ]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 21:00', 'Europe/Rome'));
    try {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('role');
            $table->string('status');
            $table->boolean('is_active');
        });
        foreach ([
            '2026_12_07_220000_create_shift_close_reports_table.php',
            '2026_12_07_230000_create_daily_task_settings_table.php',
            '2026_12_09_000100_add_subject_scope_to_daily_tasks.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        foreach ([[1, 'Admin', 'admin'], [2, 'Supervisor', 'supervisor'], [3, 'Supervisor A', 'supervisor'], [4, 'Supervisor B', 'supervisor'], [5, 'Inactive', 'supervisor'], [6, 'Cleaner', 'cleaner']] as [$id, $name, $role]) {
            DB::table('users')->insert(['id' => $id, 'name' => $name, 'role' => $role, 'status' => 'approved', 'is_active' => $id !== 5]);
        }
        $admin = User::findOrFail(1);
        $supervisor = User::findOrFail(2);
        $preview = Mockery::mock(RolePreviewContext::class);
        $preview->shouldReceive('assertWritable')->andReturnNull();
        app()->instance(RolePreviewContext::class, $preview);

        expect(DailyTaskSettings::subjectIds(DailyTaskSettings::PLAN))->toBeNull();
        expect(array_keys(DailyTaskSettings::subjectOptions()))->not->toContain(6, 5);
        $settings = ['enabled' => true, 'assignee_ids' => [2], 'restrict_subjects' => true, 'subject_ids' => [1, 3]];
        DailyTaskSettings::save($admin, DailyTaskSettings::PLAN, $settings);
        expect(DailyTaskSettings::assigned(DailyTaskSettings::PLAN, $supervisor))->toBeTrue()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::PLAN, $admin))->toBeFalse()
            ->and(DailyTaskSettings::subjects(DailyTaskSettings::PLAN)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all())->toBe([1, 3])
            ->and(DailyTaskSettings::subjects(DailyTaskSettings::PLAN, ['admin', 'supervisor'])->pluck('id')->map(fn ($id) => (int) $id)->all())->toBe([1, 3]);
        expect(fn () => DailyTaskSettings::save($admin, DailyTaskSettings::PLAN, array_replace($settings, ['subject_ids' => [6]])))->toThrow(ValidationException::class);
        expect(fn () => DailyTaskSettings::save($admin, DailyTaskSettings::PLAN, array_replace($settings, ['subject_ids' => [5]])))->toThrow(ValidationException::class);
        expect(fn () => DailyTaskSettings::save($admin, DailyTaskSettings::PLAN, array_replace($settings, ['subject_ids' => []])))->toThrow(ValidationException::class);

        DailyTaskSettings::save($admin, DailyTaskSettings::CLOSE, array_replace($settings, ['subject_ids' => [3]]));
        $service = new ShiftCloseService;
        $first = $service->save($supervisor, '2026-12-09', ['extra' => 'none'], [], false);
        expect($first->covered_people)->toBe([['id' => 3, 'name' => 'Supervisor A']]);
        DailyTaskSettings::save($admin, DailyTaskSettings::CLOSE, array_replace($settings, ['subject_ids' => [4]]));
        $again = $service->save($supervisor, '2026-12-09', ['extra' => 'none'], [], false);
        expect($again->covered_people)->toBe($first->covered_people)
            ->and(ShiftCloseService::coveredPeople())->toBe([['id' => 4, 'name' => 'Supervisor B']])
            ->and(DailyTaskSettings::subjectIds(DailyTaskSettings::PLAN))->toBe([1, 3]);
        DailyTaskSettings::save($admin, DailyTaskSettings::PLAN, array_replace($settings, ['restrict_subjects' => false, 'subject_ids' => []]));
        expect(DailyTaskSettings::subjectIds(DailyTaskSettings::PLAN))->toBeNull();
    } finally {
        CarbonImmutable::setTestNow();
        DB::purge('daily_scope_test');
        config(['database.default' => $original]);
    }
});
