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


it('tries known working-language phrases and both keyboard layouts', function () {
    expect(\App\Services\SearchLanguage::alternatives('не пришли деньги'))->toContain('зарплата')
        ->and(\App\Services\SearchLanguage::alternatives('gthxfnrb'))->toContain('перчатки')
        ->and(\App\Services\SearchLanguage::alternatives('ыфмщтф'))->toContain('savona');
});

it('tolerates one Unicode typo or adjacent transposition without broad numeric matches', function () {
    expect(\App\Services\SearchLanguage::fuzzy('перчтки', 'Перчатки'))->toBeTrue()
        ->and(\App\Services\SearchLanguage::fuzzy('перчтаки', 'Перчатки'))->toBeTrue()
        ->and(\App\Services\SearchLanguage::fuzzy('перчтко', 'Перчатки'))->toBeFalse()
        ->and(\App\Services\SearchLanguage::fuzzy('12345', '12346'))->toBeFalse();
});

it('finds an instruction excerpt at the rendered block rather than a media path', function () {
    $article = new Instruction(['title' => 'Поверхности', 'blocks' => [
        ['type'=>'image', 'data'=>['image'=>'marble.png','caption'=>'Образец']],
        ['type'=>'text', 'data'=>['title'=>'Натуральный камень','content'=>'<p>Для очистки мрамора используется подходящее средство.</p>']],
    ]]);
    $result = \App\Services\InstructionSearchFragment::find($article, 'мрамор');
    expect($result['anchor'])->toBe('section-1')
        ->and($result['section'])->toBe('Натуральный камень')
        ->and($result['description'])->toContain('мрамора')
        ->and(\App\Services\InstructionSearchFragment::find($article, 'marble.png'))->toBeNull();
});

it('links inventory search cards directly to a product without altering original spelling', function () {
    $url = route('page-applications.inventory', ['product'=>42]);
    $html = \Illuminate\Support\Facades\Blade::render('<x-mobile.search-result :item="$item" group="inventory" query="перч" />', [
        'item' => ['title'=>'Перчатки', 'subtitle'=>'Расходники', 'url'=>$url, 'icon'=>'cube'],
    ]);
    expect($html)->toContain('product=42', '<strong class="font-bold">Перч</strong>атки')
        ->not->toContain('</strong> атки');
});


it('lets long result titles and descriptions wrap using the mobile card typography', function () {
    $title = str_repeat('Длинное название ', 6);
    $description = str_repeat('Подробности результата ', 8);
    $html = \Illuminate\Support\Facades\Blade::render('<x-mobile.search-result :item="$item" group="pages" query="длинное" />', [
        'item' => ['title' => trim($title), 'subtitle' => 'Длинный адрес', 'description' => trim($description), 'section' => 'Раздел с длинным названием', 'url' => route('page-menu'), 'icon' => 'document'],
    ]);
    expect($html)->toContain(trim($description), 'text-[16px]', 'leading-[22px]', '[overflow-wrap:anywhere]')
        ->not->toContain('line-clamp-2');
});


it('completes queries from visible result titles and does not repeat the query', function () {
    $groups = [
        'actions' => ['items' => [['title' => 'Запросить отпуск']]],
        'pages' => ['items' => [['title' => 'Отпуск'], ['title' => 'Отпускной график']]],
        'requests' => ['items' => [['title' => 'Отпуск сотрудника']]],
    ];

    $suggestions = AcademySearch::suggestions($groups, 'отп');
    expect($suggestions)->toContain('Отпуск', 'Отпускной график')
        ->not->toContain('Отпуск сотрудника')
        ->and(count($suggestions))->toBeLessThanOrEqual(3)
        ->and(AcademySearch::suggestions($groups, 'о'))->toBe([])
        ->and(AcademySearch::suggestions(['pages' => ['items' => [['title' => 'Отпуск']]]], 'отпуск'))->toBe([]);
});

it('recognizes practical work phrases without changing access scopes', function () {
    expect(\App\Services\SearchLanguage::alternatives('сломался пылесос'))->toContain('пылесос')
        ->and(\App\Services\SearchLanguage::alternatives('хочу в отпуск'))->toContain('отпуск')
        ->and(\App\Services\SearchLanguage::alternatives('нет интернета'))->toContain('wi-fi');

    $actor = new \App\Models\User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $actions = collect(app(\App\Services\SearchRegistry::class)->actions($actor));
    $result = $actions->first(fn ($row) => AcademySearch::matches('поменять график', $row['title'], $row['keywords']));
    expect($result['url'])->toBe(route('page-applications.schedule'))
        ->and($actions->pluck('url'))->not->toContain(route('page-coachings.create'));
});


it('uses role context only to break ties between relevant results', function () {
    $own = ['title' => 'Мои контроли', 'url' => '/own', 'search_roles' => ['cleaner']];
    $all = ['title' => 'Все контроли', 'url' => '/all', 'search_roles' => ['supervisor', 'admin']];
    $exact = ['title' => 'Контроли', 'url' => '/exact'];

    expect(AcademySearch::rankScore($own, 'контроли', 'pages', 'cleaner'))
        ->toBeGreaterThan(AcademySearch::rankScore($all, 'контроли', 'pages', 'cleaner'))
        ->and(AcademySearch::rankScore($all, 'контроли', 'pages', 'supervisor'))
        ->toBeGreaterThan(AcademySearch::rankScore($own, 'контроли', 'pages', 'supervisor'))
        ->and(AcademySearch::rankScore($exact, 'контроли', 'pages', 'cleaner'))
        ->toBeGreaterThan(AcademySearch::rankScore($own, 'контроли', 'pages', 'cleaner', ['/own']));
});

it('prioritizes recently opened authorized matches without changing exact relevance', function () {
    $first = ['title' => 'Квартира 12', 'url' => '/apartments/12'];
    $second = ['title' => 'Квартира 15', 'url' => '/apartments/15'];
    $history = ['/apartments/15', '/hidden'];
    expect(AcademySearch::rankScore($second, 'квартира', 'apartments', 'cleaner', $history))
        ->toBeGreaterThan(AcademySearch::rankScore($first, 'квартира', 'apartments', 'cleaner', $history))
        ->and(AcademySearch::rankScore($second, 'квартира', 'apartments', '', $history))
        ->toBe(AcademySearch::rankScore($first, 'квартира', 'apartments', '', $history))
        ->and(AcademySearch::rankScore($first, 'квартира 12', 'apartments', 'cleaner', $history))
        ->toBeGreaterThan(AcademySearch::rankScore($second, 'квартира 12', 'apartments', 'cleaner', $history));
});

it('does not use role personalization to add destinations to the cleaner registry', function () {
    $actor = new \App\Models\User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $registry = app(\App\Services\SearchRegistry::class);
    $pages = collect($registry->pages($actor));
    $actions = collect($registry->actions($actor));
    expect($pages->firstWhere('title', 'Мои контроли')['search_roles'])->toContain('cleaner')
        ->and($actions->firstWhere('title', 'Запросить отпуск')['search_roles'])->toContain('cleaner')
        ->and($actions->pluck('url'))->not->toContain(route('page-coachings.create'));
});


it('recognizes work concepts from word forms and combinations rather than exact phrases', function () {
    expect(\App\Services\SearchConcepts::alternatives('как мне поменять завтрашнюю смену?'))->toContain('график')
        ->and(\App\Services\SearchConcepts::alternatives('когда наконец получу свою зарплату'))->toContain('зарплата')
        ->and(\App\Services\SearchConcepts::alternatives('как отмыть белый налет на душевой'))->toContain('известков')
        ->and(\App\Services\SearchConcepts::alternatives('что делать если потеряла ключи'))->toContain('ключи')
        ->and(\App\Services\SearchConcepts::alternatives('non funziona aspirapolvere'))->toContain('пылесос')
        ->and(\App\Services\SearchConcepts::alternatives('закончились наволочки'))->toContain('постельное белье');
});

it('does not expand ambiguous concepts, numeric identifiers or unrelated word fragments', function () {
    expect(\App\Services\SearchConcepts::alternatives('пылесос и перчатки'))->toBe([])
        ->and(\App\Services\SearchConcepts::alternatives('ключи 123'))->toBe([])
        ->and(\App\Services\SearchConcepts::alternatives('ключевой момент'))->toBe([])
        ->and(\App\Services\SearchConcepts::alternatives('пыл'))->toBe([])
        ->and(\App\Services\SearchConcepts::alternatives('отпуск'))->toBe([]);
});

it('finds the native introduction by name or its exact in-app path without a browser address bar', function () {
    $previous = app()->environment();
    app()->instance('env', 'mobiledev');
    try {
        $actor = new \App\Models\User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
        $rows = collect(app(\App\Services\SearchRegistry::class)->pages($actor));
        $row = $rows->first(fn ($item) => $item['url'] === route('page-home', ['guide' => 1]));
        expect($row)->not->toBeNull();
        expect($row['full_navigation'])->toBeTrue();
        expect(AcademySearch::matches('обучение', $row['title'], $row['keywords']))->toBeTrue();
        expect(AcademySearch::matches('/home?guide=1', $row['title'], $row['keywords']))->toBeTrue();
    } finally {
        app()->instance('env', $previous);
    }
});
