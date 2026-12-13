<?php

use App\Services\Forms\StaffRequestStatistics;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');
    foreach (['inventory_requests', 'day_off_requests', 'vacation_requests', 'salary_questions', 'schedule_questions', 'feedback_suggestions'] as $name) {
        Schema::create($name, function (Blueprint $table): void {
            $table->id();
            $table->string('status');
            $table->text('admin_comment')->nullable();
            $table->timestamps();
        });
    }
    foreach ([
        'inventory_request_lines' => 'inventory_request_id',
        'day_off_request_days' => 'day_off_request_id',
        'vacation_request_days' => 'vacation_request_id',
    ] as $name => $foreign) {
        Schema::create($name, function (Blueprint $table) use ($foreign): void {
            $table->id();
            $table->unsignedBigInteger($foreign);
            $table->string('status');
            $table->text('admin_comment')->nullable();
        });
    }
    foreach ([
        'salary_question_decisions' => 'salary_question_id',
        'schedule_question_decisions' => 'schedule_question_id',
        'feedback_suggestion_decisions' => 'feedback_suggestion_id',
    ] as $name => $foreign) {
        Schema::create($name, function (Blueprint $table) use ($foreign): void {
            $table->id();
            $table->unsignedBigInteger($foreign);
        });
    }
    Schema::create('structured_request_decisions', function (Blueprint $table): void {
        $table->id();
        $table->string('kind');
        $table->unsignedBigInteger('request_id');
    });
    (require database_path('migrations/2026_12_13_190000_create_staff_form_attachment_syncs.php'))->up();
});

afterEach(function (): void {
    DB::purge('sqlite');
});

it('reports current outcomes once per request and counts versions and rejection reasons separately', function (): void {
    $date = '2026-12-13 12:00:00';
    $insert = fn (string $table, string $status, ?string $reason = null, ?string $at = null) =>
        DB::table($table)->insertGetId(['status' => $status, 'admin_comment' => $reason, 'created_at' => $at ?? $date, 'updated_at' => $date]);
    $inventory = $insert('inventory_requests', 'partially_approved');
    $dayOff = $insert('day_off_requests', 'rejected');
    $insert('vacation_requests', 'approved');
    $salary = $insert('salary_questions', 'rejected', 'Начисления проверены');
    $insert('schedule_questions', 'in_progress');
    $insert('feedback_suggestions', 'reviewed');
    $insert('salary_questions', 'approved', null, '2026-12-14 00:00:00');
    DB::table('inventory_request_lines')->insert([
        ['inventory_request_id' => $inventory, 'status' => 'partially_approved', 'admin_comment' => 'Нет в наличии'],
        ['inventory_request_id' => $inventory, 'status' => 'approved', 'admin_comment' => null],
    ]);
    DB::table('day_off_request_days')->insert([
        ['day_off_request_id' => $dayOff, 'status' => 'rejected', 'admin_comment' => null],
        ['day_off_request_id' => $dayOff, 'status' => 'rejected', 'admin_comment' => 'Нет замены'],
    ]);
    DB::table('salary_question_decisions')->insert([
        ['salary_question_id' => $salary], ['salary_question_id' => $salary],
    ]);
    DB::table('structured_request_decisions')->insert(['kind' => 'inventory', 'request_id' => $inventory]);
    \App\Models\StaffFormAttachmentSync::query()->create(['kind' => 'salary', 'request_id' => $salary, 'state' => 'attention', 'last_error' => 'upload_unconfirmed']);
    $report = app(StaffRequestStatistics::class)->report('2026-12-13', '2026-12-13');
    expect($report['totals'])->toMatchArray([
        'total' => 6, 'approved' => 1, 'partial' => 1, 'rejected' => 2, 'open' => 1, 'reviewed' => 1, 'other' => 0, 'versions' => 3,
    ]);
    $rows = collect($report['rows'])->keyBy('kind');
    expect($rows['inventory']['reason_total'])->toBe(1)
        ->and($rows['day_off']['reason_total'])->toBe(2)
        ->and($rows['day_off']['without_reason'])->toBe(1)
        ->and($rows['salary']['reasons'])->toBe([['reason' => 'Начисления проверены', 'count' => 1]])
        ->and($report['issue_count'])->toBe(1);
});
