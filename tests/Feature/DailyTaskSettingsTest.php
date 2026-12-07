<?php

use App\Models\User;
use App\Services\Tasks\DailyTaskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('preserves fallback and separates shared planning from individual closing settings', function () {
    $original = config('database.default');
    config([
        'database.connections.daily_task_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.default' => 'daily_task_test',
        'shift-close.assignee_ids' => [2],
        'shift-close.start_time' => null,
    ]);
    try {
        $admin = (new User)->forceFill(['id' => 1, 'role' => 'admin', 'status' => 'approved', 'is_active' => true]);
        $first = (new User)->forceFill(['id' => 2, 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
        $second = (new User)->forceFill(['id' => 3, 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
        $cleaner = (new User)->forceFill(['id' => 4, 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
        expect(DailyTaskSettings::assigned(DailyTaskSettings::PLAN, $admin))->toBeTrue()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::PLAN, $first))->toBeFalse()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $first))->toBeTrue();

        $migration = require database_path('migrations/2026_12_07_230000_create_daily_task_settings_table.php');
        $migration->up();
        DB::table('daily_task_settings')->insert([
            ['kind' => DailyTaskSettings::PLAN, 'enabled' => true, 'assignee_ids' => '[2,3]', 'start_time' => '18:00'],
            ['kind' => DailyTaskSettings::CLOSE, 'enabled' => true, 'assignee_ids' => '[3]', 'start_time' => null],
        ]);
        expect(DailyTaskSettings::assigned(DailyTaskSettings::PLAN, $admin))->toBeFalse()
            ->and(DailyTaskSettings::canPlan($admin))->toBeTrue()
            ->and(DailyTaskSettings::canPlan($first))->toBeTrue()
            ->and(DailyTaskSettings::canPlan($second))->toBeTrue()
            ->and(DailyTaskSettings::canPlan($cleaner))->toBeFalse()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $first))->toBeFalse()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $second))->toBeTrue()
            ->and(DailyTaskSettings::started(DailyTaskSettings::PLAN, CarbonImmutable::parse('2026-12-07 17:59', 'Europe/Rome')))->toBeFalse()
            ->and(DailyTaskSettings::started(DailyTaskSettings::PLAN, CarbonImmutable::parse('2026-12-07 18:00', 'Europe/Rome')))->toBeTrue();

        DB::table('daily_task_settings')->where('kind', DailyTaskSettings::PLAN)->update(['enabled' => false]);
        expect(DailyTaskSettings::canPlan($first))->toBeFalse()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $second))->toBeTrue();
        expect(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $admin))->toBeFalse();
        DB::table('daily_task_settings')->where('kind', DailyTaskSettings::CLOSE)->update(['assignee_ids' => '[1,3,4]']);
        expect(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $admin))->toBeTrue()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $second))->toBeTrue()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $cleaner))->toBeFalse();
        DB::table('daily_task_settings')->where('kind', DailyTaskSettings::CLOSE)->update(['assignee_ids' => '[]']);
        expect(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $first))->toBeFalse()
            ->and(DailyTaskSettings::assigned(DailyTaskSettings::CLOSE, $second))->toBeFalse();
    } finally {
        DB::purge('daily_task_test');
        config(['database.default' => $original]);
    }
});
