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


it('matches search words in a different order and across fields', function () {
    expect(AcademySearch::matches('савона милан', 'Милан', 'улица Савона'))->toBeTrue()
        ->and(AcademySearch::matches('савона комо', 'Милан', 'улица Савона'))->toBeFalse()
        ->and(AcademySearch::matches('БЕЛЬЁ', 'Постельное белье'))->toBeTrue();
});

it('indexes request action aliases and real page destinations', function () {
    $actor = new \App\Models\User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $actions = collect(app(\App\Services\SearchRegistry::class)->actions($actor));

    $result = $actions->first(fn ($row) => AcademySearch::matches('отгул', $row['title'], $row['keywords']));
    expect($result['url'])->toBe(route('page-applications.weekend'))
        ->and($result['request_kind'])->toBe('day_off')
        ->and($actions->pluck('url'))->not->toContain(route('page-coachings.create'));
});

it('does not expose panels or recent records to unapproved users', function () {
    $actor = new \App\Models\User(['role' => 'admin', 'status' => 'approved', 'is_active' => false]);
    expect(app(\App\Services\SearchRegistry::class)->panels($actor))->toBe([])
        ->and(app(\App\Services\SearchRegistry::class)->pages($actor))->toBe([])
        ->and(app(AcademySearch::class)->recent($actor, [['query'=>'админ', 'url'=>url('/admin')]]))->toBe([]);
});

it('does not expose any Filament navigation when the panel denies access', function () {
    $actor = \Mockery::mock(\App\Models\User::class)->makePartial();
    $actor->shouldReceive('isApproved')->andReturn(true);
    $actor->shouldReceive('canAccessPanel')->andReturn(false);
    expect(app(\App\Services\SearchRegistry::class)->panels($actor))->toBe([]);
});

it('shows a strong match only when the destination is unambiguous', function () {
    $action = ['title'=>'Запросить отпуск', 'url'=>route('page-applications.vacation'), 'keywords'=>'отпуск vacation'];
    $groups = ['actions'=>['items'=>[$action]]];
    expect(AcademySearch::bestMatch($groups, 'отпуск')['item'])->toBe($action);
    $groups['instructions'] = ['items'=>[['title'=>'Отпуск', 'url'=>'/instructions/leave']]];
    expect(AcademySearch::bestMatch($groups, 'отпуск'))->toBeNull();
});

it('renders a request result using the existing request icon and status component', function () {
    $html = \Illuminate\Support\Facades\Blade::render('<x-mobile.search-result :item="$item" group="requests" query="отпуск" />', [
        'item' => [
            'title' => 'Отпуск',
            'subtitle' => '№ 25',
            'url' => route('page-applications', ['request'=>'vacation:25']),
            'icon' => 'calendar-days',
            'request_kind' => 'vacation',
            'status' => 'Одобрено',
            'tone' => 'green',
        ],
    ]);
    expect($html)->toContain('Одобрено', 'Отпуск', 'vacation%3A25', '<svg');
});
