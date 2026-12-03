<?php

use App\Filament\Support\SupervisorWorkspaceNavigation;
use App\Models\User;
use App\Services\Authorization\SupervisorPanelAccess;
use Illuminate\Support\Facades\Route;

it('uses existing routes for supervisor tools and never links to administration', function () {
    foreach (SupervisorWorkspaceNavigation::entries() as $entry) {
        expect(Route::has($entry[3]))->toBeTrue();
        expect($entry[3])->not->toStartWith('filament.admin.');
    }
});

it('does not expose supervisor shortcuts to guests or cleaners', function () {
    $cleaner = new User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);

    expect(SupervisorWorkspaceNavigation::dashboardLinks(null))->toBe([])
        ->and(SupervisorWorkspaceNavigation::dashboardLinks($cleaner))->toBe([]);
});

it('offers granted supervisors working tools without administration access', function () {
    $user = new User(['role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($user);
    $this->mock(SupervisorPanelAccess::class, function ($mock) use ($user) {
        $mock->shouldReceive('canUseSupervisorPanel')->with($user)->andReturn(true);
    });

    $labels = array_column(SupervisorWorkspaceNavigation::dashboardLinks($user), 'label');

    expect($labels)->toContain('Фокус и планер', 'Задачи', 'Провести контроль', 'Записать коучинг', 'Антикапля', 'Календари сотрудников', 'Аналитика качества')
        ->and($user->canAccessPanel(\Filament\Facades\Filament::getPanel('admin')))->toBeFalse()
        ->and($user->canEditEmployeeCalendars())->toBeFalse();
});
