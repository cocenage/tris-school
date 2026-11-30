<?php

use App\Models\User;
use App\Services\MobileProfileSummary;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
        'database.connections.sqlite.url' => null,
    ]);
    DB::purge('sqlite');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 12:00:00', 'Europe/Rome'));

    Schema::create('control_responses', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->unsignedBigInteger('cleaner_id')->nullable();
        $table->date('inspection_date')->nullable();
        $table->date('cleaning_date')->nullable();
        $table->timestamp('sent_at')->nullable();
        $table->string('status')->default('sent');
        $table->string('result_zone')->nullable();
        $table->timestamps();
    });
    Schema::create('coachings', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('supervisor_id')->nullable();
        $table->unsignedBigInteger('user_id');
        $table->date('inspection_date')->nullable();
        $table->string('status')->default('sent');
        $table->timestamps();
    });
    $this->supervisor = new User(['role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->supervisor->id = 1;
    $this->actingAs($this->supervisor);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    DB::purge('sqlite');
});

it('counts completed checks by supervisor, unique checked employees and real activity for the current calendar month', function () {
    foreach ([
        [1, 11, '2026-11-01', 'sent'],
        [1, 11, '2026-11-02', 'sent'],
        [1, 12, '2026-11-30', 'sent'],
        [1, null, '2026-11-30', 'sent'],
        [1, 13, '2026-11-30', 'draft'],
        [2, 13, '2026-11-30', 'sent'],
        [1, 14, '2026-10-31', 'sent'],
        [1, 15, '2026-12-01', 'sent'],
    ] as [$supervisor, $cleaner, $date, $status]) {
        DB::table('control_responses')->insert([
            'supervisor_id' => $supervisor, 'cleaner_id' => $cleaner,
            'inspection_date' => $date, 'status' => $status, 'result_zone' => 'green',
        ]);
    }
    foreach ([[1, 'sent'], [1, 'draft'], [2, 'sent']] as [$supervisor, $status]) {
        DB::table('coachings')->insert([
            'supervisor_id' => $supervisor, 'user_id' => 11,
            'inspection_date' => '2026-11-30', 'status' => $status,
        ]);
    }

    $summary = app(MobileProfileSummary::class)->forEmployee($this->supervisor);

    expect($summary['manager'])->toBeTrue()
        ->and($summary['control_count'])->toBe(4)
        ->and($summary['checked_employees'])->toBe(2)
        ->and($summary['active_days'])->toBe(3)
        ->and($summary['coaching_count'])->toBe(1)
        ->and($summary['activity'])->toBe([2, 0, 0, 0, 0, 0, 0, 0, 0, 2]);
});

it('counts received checks rather than authored checks for a cleaner', function () {
    $cleaner = new User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $cleaner->id = 11;
    $this->actingAs($cleaner);

    DB::table('control_responses')->insert([
        ['supervisor_id' => 1, 'cleaner_id' => 11, 'inspection_date' => '2026-11-30', 'status' => 'sent'],
        ['supervisor_id' => 11, 'cleaner_id' => 12, 'inspection_date' => '2026-11-30', 'status' => 'sent'],
    ]);

    $summary = app(MobileProfileSummary::class)->forEmployee($cleaner);
    expect($summary['manager'])->toBeFalse()->and($summary['control_count'])->toBe(1)
        ->and($summary['checked_employees'])->toBeNull();
});


it('starts a new month on its first day without carrying over November checks', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 12:00:00', 'Europe/Rome'));
    DB::table('control_responses')->insert([
        ['supervisor_id' => 1, 'cleaner_id' => 11, 'inspection_date' => '2026-11-30', 'status' => 'sent'],
        ['supervisor_id' => 1, 'cleaner_id' => 11, 'inspection_date' => '2026-12-01', 'status' => 'sent'],
    ]);
    $summary = app(MobileProfileSummary::class)->forEmployee($this->supervisor);
    expect($summary['date_from'])->toBe('2026-12-01')
        ->and($summary['date_to'])->toBe('2026-12-01')
        ->and($summary['month_label'])->toBe('декабрь')
        ->and($summary['control_count'])->toBe(1)
        ->and($summary['activity'])->toBe([1]);
});
