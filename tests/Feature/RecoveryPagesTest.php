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
