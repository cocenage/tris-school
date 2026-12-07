<?php

use App\Models\ShiftCloseReport;
use App\Models\User;
use App\Services\RolePreviewContext;
use App\Services\ShiftCloseService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('saves two separate shift reports and never completes the other supervisor report', function () {
    $original = config('database.default');
    config([
        'database.connections.shift_close_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.default' => 'shift_close_test',
        'shift-close.assignee_ids' => [10, 20],
        'shift-close.day_boundary_hour' => 4,
        'shift-close.start_time' => '20:00',
    ]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 01:52', 'Europe/Rome'));
    try {
        Schema::create('users', fn (Blueprint $table) => $table->id());
        $migration = require database_path('migrations/2026_12_07_220000_create_shift_close_reports_table.php');
        $migration->up();
        DB::table('users')->insert([['id' => 10], ['id' => 20]]);
        $first = (new User)->forceFill(['id' => 10, 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
        $second = (new User)->forceFill(['id' => 20, 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
        $preview = Mockery::mock(RolePreviewContext::class);
        $preview->shouldReceive('assertWritable')->andReturnNull();
        app()->instance(RolePreviewContext::class, $preview);
        $service = new ShiftCloseService;
        $date = '2026-12-06';
        $answers = collect(ShiftCloseService::QUESTIONS)->map(fn ($question) => array_key_first($question[1]))->all();

        expect($service->visible($first, $date, CarbonImmutable::now('Europe/Rome'), true))->toBeTrue();
        $service->save($second, $date, ['extra' => 'none'], [], false);
        $service->save($first, $date, $answers, [], true);
        $service->save($first, $date, ['extra' => 'added'], ['extra' => 'Late stale draft'], false);
        expect(ShiftCloseReport::query()->count())->toBe(2)
            ->and($service->report($first, $date)->submitted_at)->not->toBeNull()
            ->and($service->report($first, $date)->answers['extra'])->toBe('none')
            ->and($service->report($second, $date)->submitted_at)->toBeNull();
        $service->save($second, $date, $answers, [], true);
        expect($service->report($second, $date)->submitted_at)->not->toBeNull();
    } finally {
        CarbonImmutable::setTestNow();
        DB::purge('shift_close_test');
        config(['database.default' => $original]);
    }
});
