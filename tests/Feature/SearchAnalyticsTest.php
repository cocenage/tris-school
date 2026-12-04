<?php

use App\Filament\Pages\SearchStatistics;
use App\Services\Analytics\SearchAnalytics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('separates found, empty and failed search attempts', function () {
    $found = SearchAnalytics::metrics('  БЕЛЬЁ ', 'cleaner', ['groups' => ['instructions' => ['total' => 12]], 'failed' => false], 43);
    expect($found['query'])->toBe('белье')
        ->and($found['outcome'])->toBe('found')
        ->and($found['result_count'])->toBe(12)
        ->and($found['top_group'])->toBe('instructions')
        ->and($found['duration_ms'])->toBe(43)
        ->and(SearchAnalytics::metrics('отпуск', 'cleaner', ['groups' => [], 'failed' => false], 9)['outcome'])->toBe('empty')
        ->and(SearchAnalytics::metrics('отпуск', 'cleaner', ['groups' => [], 'failed' => true], 9)['outcome'])->toBe('error');
});

it('does not store obvious sensitive query strings', function () {
    foreach (['name@example.com', '+39 3331234567', 'https://example.com', 'пароль от двери', 'код доступа', 'token secret', 'квартира 123', 'от'] as $query) {
        expect(SearchAnalytics::queryLabel($query))->toBeNull();
    }
    expect(SearchAnalytics::queryLabel('  запросить   отпуск '))->toBe('запросить отпуск');
});

it('aggregates search attempts and excludes errors from the empty rate', function () {
    $migration = require database_path('migrations/2026_12_04_180000_create_academy_search_events_table.php');
    if (!Schema::connection('analytics')->hasTable('academy_search_events')) {
        $migration->up();
    }
    try {
        $service = app(SearchAnalytics::class);
        $service->record(SearchAnalytics::metrics('отпуск', 'cleaner', ['groups' => ['actions' => ['total' => 3]], 'failed' => false], 100));
        $service->record(SearchAnalytics::metrics('пылесос', 'cleaner', ['groups' => [], 'failed' => false], 200));
        $service->record(SearchAnalytics::metrics('пылесос', 'cleaner', ['groups' => [], 'failed' => true], 900));
        $stats = $service->summarize(7);
        expect($stats['available'])->toBeTrue()
            ->and($stats['total'])->toBe(3)
            ->and($stats['empty_rate'])->toBe(50.0)
            ->and($stats['average_ms'])->toBe(150)
            ->and($stats['missing'])->toBe([['label' => 'пылесос', 'total' => 1]]);
    } finally {
        DB::connection('analytics')->table('academy_search_events')->delete();
        $migration->down();
    }
});

it('denies anonymous access to the search statistics page', function () {
    expect(SearchStatistics::canAccess())->toBeFalse();
});
