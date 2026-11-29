<?php

use App\Services\StaffDirectory;
use App\Http\Middleware\SafeguardRolePreviewData;
use Illuminate\Support\Facades\Route;

it('registers the staff directory and detail behind authenticated approved access and role preview protection', function () {
    foreach (['page-users' => 'users', 'page-users.show' => 'users/{employee}'] as $name => $uri) {
        $route = Route::getRoutes()->getByName($name);
        expect($route->uri())->toBe($uri)
            ->and($route->gatherMiddleware())->toContain('auth', 'approved', SafeguardRolePreviewData::class);
    }
});

it('uses the effective calendar state and only approved unsuperseded absence sources for avatar status', function () {
    expect(StaffDirectory::statusForDay(['state' => 'planned_work']))->toBe('work')
        ->and(StaffDirectory::statusForDay(['state' => 'regular_day_off']))->toBe('off')
        ->and(StaffDirectory::statusForDay(['state' => 'no_work']))->toBe('no_work')
        ->and(StaffDirectory::statusForDay(['state' => 'unknown_schedule']))->toBe('unknown')
        ->and(StaffDirectory::statusForDay(['state' => 'approved_absence', 'sources' => [
            ['type' => 'vacation', 'status' => 'pending'],
            ['type' => 'vacation', 'status' => 'approved', 'superseded' => true],
            ['type' => 'day_off', 'status' => 'approved'],
        ]]))->toBe('off')
        ->and(StaffDirectory::statusForDay(['state' => 'approved_absence', 'sources' => [
            ['type' => 'vacation', 'status' => 'approved'],
        ]]))->toBe('vacation');
});
