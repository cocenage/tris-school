<?php

use App\Models\User;
use App\Services\StaffDirectory;
use Illuminate\Support\Facades\Blade;

it('separates known working days, absences and missing schedules', function () {
    foreach (['work', 'off', 'vacation', 'absence', 'no_work', 'unknown'] as $status) {
        expect(StaffDirectory::matchesTodayFilter($status, 'all'))->toBeTrue()
            ->and(StaffDirectory::matchesTodayFilter($status, 'work'))->toBe($status === 'work')
            ->and(StaffDirectory::matchesTodayFilter($status, 'off'))->toBe(in_array($status, ['off', 'vacation', 'absence', 'no_work'], true))
            ->and(StaffDirectory::matchesTodayFilter($status, 'unknown'))->toBe($status === 'unknown');
    }
});

it('renders monthly history destinations from monthly summary without trusting a cleaner supplied employee id', function () {
    $actor = new User(['name' => 'Cleaner', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $actor->id = 10;
    $this->actingAs($actor);
    $summary = [
        'manager' => false, 'month_label' => 'декабрь',
        'date_from' => '2026-12-01', 'date_to' => '2026-12-02',
        'control_count' => 1, 'coaching_count' => 2, 'antigoccia_count' => 3,
        'controls' => collect(), 'activity' => [0],
    ];
    $html = html_entity_decode(Blade::render('<x-mobile.profile-quality :summary="$summary" :employee-id="10" />', compact('summary')));
    foreach (['control', 'coaching', 'anti'] as $type) {
        expect($html)->toContain(route('page-checks', ['type' => $type, 'completed' => '1', 'dateFrom' => '2026-12-01', 'dateTo' => '2026-12-02', 'fromProfile' => '10']));
    }
    expect($html)->not->toContain('employeeId=', 'fillerId=', 'wire:navigate');

    $manager = new User(['name' => 'Supervisor', 'role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $manager->id = 20;
    $this->actingAs($manager);
    $html = html_entity_decode(Blade::render('<x-mobile.profile-quality :summary="$summary" :employee-id="10" />', compact('summary')));
    expect($html)->toContain(
        route('page-checks', ['type' => 'control', 'completed' => '1', 'employeeId' => '10', 'dateFrom' => '2026-12-01', 'dateTo' => '2026-12-02', 'fromProfile' => '10']),
        route('page-checks', ['type' => 'coaching', 'completed' => '1', 'employeeId' => '10', 'dateFrom' => '2026-12-01', 'dateTo' => '2026-12-02', 'fromProfile' => '10']),
        route('page-checks', ['type' => 'anti', 'completed' => '1', 'fillerId' => '10', 'dateFrom' => '2026-12-01', 'dateTo' => '2026-12-02', 'fromProfile' => '10'])
    );
});
