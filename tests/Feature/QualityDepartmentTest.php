<?php

use App\Models\User;
use App\Services\QualityDepartment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

it('exposes only the explicitly selected working profile fields', function () {
    $employee = new User([
        'name' => 'Олеся',
        'role' => 'supervisor',
        'email' => 'private@example.test',
        'telegram_username' => 'private_account',
        'quality_specialization' => 'Набор и обучение',
        'quality_duties' => "Обучение\nКонтроли\nОбучение",
        'quality_bio' => 'Помогает новым сотрудникам.',
        'quality_phone' => '+39 123 456 7890',
        'quality_telegram' => '@work_account',
    ]);
    $employee->id = 15;

    $card = QualityDepartment::card($employee);
    expect($card['duties'])->toBe(['Обучение', 'Контроли'])
        ->and($card['phone_url'])->toBe('tel:+391234567890')
        ->and($card['telegram_url'])->toBe('https://t.me/work_account')
        ->and(array_intersect(array_keys($card), ['email', 'telegram_username', 'birthday', 'registration_data', 'role', 'password']))->toBe([]);

    $employee->quality_phone = null;
    $employee->quality_telegram = null;
    expect(QualityDepartment::card($employee)['phone_url'])->toBeNull()
        ->and(QualityDepartment::card($employee)['telegram_url'])->toBeNull();
});

it('restricts the department directory to active approved and visible supervisors', function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
    DB::purge('sqlite');
    try {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('role');
            $table->string('status');
            $table->boolean('is_active');
            $table->date('work_started_at')->nullable();
            $table->string('telegram_avatar_path')->nullable();
            $table->string('telegram_photo_url')->nullable();
        });
        (require database_path('migrations/2026_12_02_230000_add_quality_profile_fields_to_users_table.php'))->up();
        $base = ['name' => 'Member', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true, 'quality_visible' => true];
        DB::table('users')->insert([
            ['id' => 1] + $base,
            ['id' => 2, 'role' => 'cleaner'] + $base,
            ['id' => 3, 'is_active' => false] + $base,
            ['id' => 4, 'quality_visible' => false] + $base,
            ['id' => 5, 'status' => 'pending'] + $base,
        ]);
        $actor = new User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
        $actor->id = 2;
        $this->actingAs($actor);
        $service = app(QualityDepartment::class);

        expect($service->members($actor)->pluck('id')->all())->toBe([1])
            ->and($service->members($actor, 2))->toBeEmpty()
            ->and($service->members($actor, 4))->toBeEmpty()
            ->and($actor->canViewAllStaffActivity())->toBeFalse();
    } finally {
        DB::purge('sqlite');
    }
});

it('registers the department behind approved access and preview protection', function () {
    $route = Route::getRoutes()->getByName('page-quality-department');
    expect($route->uri())->toBe('quality-department')
        ->and($route->gatherMiddleware())->toContain('auth', 'approved', \App\Http\Middleware\SafeguardRolePreviewData::class);
});


it('reuses the profile identity without rendering private profile tabs or identifiers', function () {
    $employee = new User([
        'name' => 'Олеся',
        'role' => 'supervisor',
        'quality_specialization' => 'Набор и обучение',
        'quality_duties' => "Обучение\nКонтроли",
        'quality_bio' => 'Помощь сотрудникам',
        'quality_telegram' => 'work_account',
    ]);
    $employee->id = 15;
    $employee->forceFill(['tris_id' => 'private-test-id']);
    $member = QualityDepartment::card($employee);
    $html = \Illuminate\Support\Facades\Blade::render('<x-mobile.quality-member-card :member="$member" />', compact('member'));

    expect($html)->toContain('size-[80px]', 'Олеся', 'Набор и обучение', 'Направления работы', 'Контакты', 'https://t.me/work_account')
        ->not->toContain('private-test-id', 'role="tablist"', 'profileTab', 'График не зафиксирован');
});
