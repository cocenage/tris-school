<?php

use Illuminate\Support\Facades\Route;

it('renders a standalone recovery screen with the original HTTP status', function (int $status, string $heading) {
    config(['app.debug' => false]);
    Route::get('/__test-recovery', static fn () => abort($status, 'private exception details'));
    $this->get('/__test-recovery')
        ->assertStatus($status)
        ->assertSee('data-tris-error="'.$status.'"', false)
        ->assertSee($heading)
        ->assertSee('href="/"', false)
        ->assertDontSee('private exception details');
})->with([
    [403, 'Нет доступа'],
    [404, 'Страница не найдена'],
    [419, 'Сессия истекла'],
    [500, 'Что-то пошло не так'],
]);

it('preserves JSON error responses for API clients', function () {
    config(['app.debug' => false]);
    Route::get('/__test-recovery-json', static fn () => abort(403));
    $this->getJson('/__test-recovery-json')->assertForbidden()->assertJsonStructure(['message']);
});


it('returns a real redirect response for inactive accounts even with a Livewire redirector binding', function () {
    $user = new \App\Models\User(['status' => 'approved', 'role' => 'supervisor', 'is_active' => false]);
    $user->id = 1;
    $request = \Illuminate\Http\Request::create('/profile/employee-calendars');
    $request->setUserResolver(static fn () => $user);
    $redirector = \Mockery::mock(\Illuminate\Routing\Redirector::class);
    $redirector->shouldNotReceive('route');
    $this->app->instance('redirect', $redirector);

    $response = (new \App\Http\Middleware\EnsureUserIsApproved)->handle($request, static fn () => throw new \LogicException('Inactive account was allowed through.'));
    expect($response)->toBeInstanceOf(\Symfony\Component\HttpFoundation\RedirectResponse::class)
        ->and($response->getStatusCode())->toBe(302)
        ->and($response->getTargetUrl())->toBe(route('access.rejected'));
});
