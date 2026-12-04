<?php

use App\Models\User;
use App\Services\PageLinkDestination;

it('accepts ordinary Academy routes without copying query or fragment', function () {
    expect(PageLinkDestination::normalize('/apartments/42?token=ignored#section'))->toBe('/apartments/42')
        ->and(PageLinkDestination::normalize('/home/instructions/cleaning'))->toBe('/home/instructions/cleaning')
        ->and(PageLinkDestination::normalize('/profile/checks/123'))->toBe('/profile/checks/123');
});

it('rejects external destinations and sensitive non-page routes', function (string $url) {
    expect(PageLinkDestination::normalize($url))->toBeNull();
})->with([
    'https://other.invalid/home', '//other.invalid/home', '/telegram/login',
    '/access/connect', '/profile/devices', '/apartments/42/attachments/1',
    '/checks/control/focus-v2/bootstrap', '/home/../telegram/login', '/home/%2e%2e/login',
    '/home/%2fother.invalid', '/home\\other.invalid',
]);

it('consumes the saved destination only for approved staff', function () {
    $user = new User;
    $user->forceFill(['status' => 'approved', 'is_active' => true, 'role' => 'cleaner']);
    PageLinkDestination::remember('/apartments/42');
    expect(PageLinkDestination::afterLogin($user, false))->toBe('/apartments/42')
        ->and(PageLinkDestination::afterLogin($user, false))->toBe(route('page-home', [], false));
    $user->forceFill(['status' => 'pending']);
    PageLinkDestination::remember('/apartments/42');
    expect(PageLinkDestination::afterLogin($user, false))->toBe(route('access.pending', [], false));
});

it('renders browser content restrictions only for non-admins', function (string $role, bool $protected) {
    $user = new User;
    $user->forceFill(['role' => $role, 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($user);
    $html = \Illuminate\Support\Facades\Blade::render('<x-ui.protected-content>Example</x-ui.protected-content>');
    expect(str_contains($html, 'data-tris-protected-content'))->toBe($protected);
})->with([['admin', false], ['supervisor', true], ['cleaner', true]]);
