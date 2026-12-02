<?php

use App\Http\Middleware\SafeguardRolePreviewData;
use App\Models\User;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

it('keeps the canonical requests page and legacy history link protected', function () {
    $routes = Route::getRoutes();
    foreach (['page-applications' => 'applications', 'page-profile.applications' => 'profile/applications'] as $name => $uri) {
        $route = $routes->getByName($name);
        expect($route->uri())->toBe($uri)
            ->and($route->gatherMiddleware())->toContain('auth', 'approved', SafeguardRolePreviewData::class);
    }
});

it('preserves all six request creation destinations', function () {
    foreach (['inventory', 'salary', 'weekend', 'vacation', 'schedule', 'feedback'] as $type) {
        expect(route('page-applications.'.$type, [], false))->toBe('/applications/'.$type);
    }
});

it('renders the request sheet trigger and six choices for the Academy UI', function () {
    config(['academy_ui.v1_enabled' => true, 'mobile_preview.enabled' => false]);
    $user = (new User)->forceFill(['id' => 42, 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    auth()->setUser($user);
    request()->setUserResolver(fn () => $user);

    $source = file_get_contents(glob(resource_path('views/components/profile/*page-applications.blade.php'))[0]);
    $trigger = strpos($source, '<x-mobile.page-action-bar class="tris-request-actions">');
    expect($trigger)->not->toBeFalse();
    $start = strrpos(substr($source, 0, $trigger), '@if(');
    $end = strpos($source, '</x-mobile.bottom-sheet>', $trigger);
    expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();

    $html = Blade::render(substr($source, $start, $end + strlen('</x-mobile.bottom-sheet>') - $start));

    expect($html)->toContain('data-sheet-open="tris-sheet-requestCreate"')
        ->toContain('id="tris-sheet-requestCreate"');
    foreach (['inventory', 'salary', 'weekend', 'vacation', 'schedule', 'feedback'] as $type) {
        expect($html)->toContain('href="'.route('page-applications.'.$type).'"');
    }
});
