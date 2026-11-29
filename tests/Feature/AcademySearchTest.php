<?php

use App\Models\Instruction;
use App\Services\AcademySearch;
use Illuminate\Support\Facades\Route;

it('registers the global menu behind authenticated approved access', function () {
    $route = Route::getRoutes()->getByName('page-menu');
    expect($route->uri())->toBe('menu')
        ->and($route->gatherMiddleware())->toContain('auth', 'approved');
});

it('normalizes Cyrillic case and yo in search terms', function () {
    expect(AcademySearch::normalize('  БЕЛЬЁ  '))->toBe('белье');
});

it('finds instructions by content and ranks title matches first', function () {
    $title = new Instruction(['title' => 'Постельное бельё']);
    $title->setRelation('category', null);
    $body = new Instruction([
        'title' => 'Стандарты',
        'blocks' => [['data' => ['text' => '<p>Проверьте белье</p>']]],
    ]);
    $body->setRelation('category', null);
    $unrelated = new Instruction(['title' => 'Ключи']);
    $unrelated->setRelation('category', null);

    $results = app(AcademySearch::class)->rankInstructions(collect([$body, $unrelated, $title]), 'БЕЛЬЁ');
    expect($results->all())->toBe([$title, $body]);
});
