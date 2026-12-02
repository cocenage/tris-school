<?php

use App\Support\CollectionPagination;

it('paginates filtered collections without changing their order or total', function (): void {
    $items = collect(range(1, 53))->filter(fn ($item) => $item % 2 !== 0);
    $page = CollectionPagination::make($items, 2, 12);
    expect($page->items())->toBe(range(25, 47, 2))
        ->and($page->total())->toBe(27)
        ->and($page->lastPage())->toBe(3)
        ->and($page->firstItem())->toBe(13);
});

it('clamps pages after results shrink and supports separate page names', function (): void {
    $page = CollectionPagination::make(['a', 'b', 'c'], 8, 2, 'articlesPage');
    expect($page->currentPage())->toBe(2)
        ->and($page->items())->toBe(['c'])
        ->and($page->getPageName())->toBe('articlesPage');
    $empty = CollectionPagination::make([], 9, 20);
    expect($empty->currentPage())->toBe(1)->and($empty->hasPages())->toBeFalse();
});

it('keeps the pagination navigation compact even for very long lists', function (): void {
    expect(CollectionPagination::numbers(1, 200))->toBe([1, 2, 3, '…', 200])
        ->and(CollectionPagination::numbers(100, 200))->toBe([1, '…', 100, '…', 200])
        ->and(CollectionPagination::numbers(200, 200))->toBe([1, '…', 198, 199, 200])
        ->and(CollectionPagination::numbers(2, 4))->toBe([1, 2, 3, 4]);
});
