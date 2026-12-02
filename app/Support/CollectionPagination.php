<?php

namespace App\Support;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class CollectionPagination
{
    public static function make(Collection|array $items, int $page, int $perPage, string $pageName = 'page'): LengthAwarePaginator
    {
        $items = collect($items)->values();
        $perPage = max(1, $perPage);
        $total = $items->count();
        $page = max(1, min($page, (int) ceil($total / $perPage)));

        return new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $total,
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => $pageName],
        );
    }

    /** @return array<int, int|string> */
    public static function numbers(int $current, int $last): array
    {
        if ($last <= 5) {
            return range(1, max(1, $last));
        }

        if ($current <= 3) {
            return [1, 2, 3, '…', $last];
        }

        if ($current >= $last - 2) {
            return [1, '…', $last - 2, $last - 1, $last];
        }

        return [1, '…', $current, '…', $last];
    }
}
