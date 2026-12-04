<?php

use App\Models\InventoryItem;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

it('keeps different variants of the same inventory item in separate cart lines', function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    DB::purge('sqlite');

    try {
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2026_04_17_172701_create_inventory_items_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        $item = InventoryItem::create([
            'active' => true,
            'main' => [
                'name' => 'Перчатки',
                'variants' => [
                    ['type' => 'Дорогие', 'size' => 'M'],
                    ['type' => 'Дешёвые', 'size' => 'M'],
                    ['type' => 'Дорогие', 'size' => 'L'],
                ],
            ],
        ]);

        $component = Livewire::test('forms.page-inventory');
        $variants = $component->get('catalog')[0]['variants'];
        $first = $variants[0]['key'];
        $second = $variants[1]['key'];
        $third = $variants[2]['key'];

        expect(array_unique([$first, $second, $third]))->toHaveCount(3);

        $component->call('addToCart', $first, 3)
            ->assertSet('selected', [$first => ['requested_qty' => 3]])
            ->call('addToCart', $second, 1)
            ->assertSet('selected', [
                $first => ['requested_qty' => 3],
                $second => ['requested_qty' => 1],
            ])
            ->assertSee('data-inventory-cart-count="2"', false)
            ->call('addToCart', $first, 2)
            ->assertSet('selected', [
                $first => ['requested_qty' => 5],
                $second => ['requested_qty' => 1],
            ])
            ->assertSee('data-inventory-cart-count="2"', false)
            ->call('addToCart', $third, 1)
            ->assertSee('data-inventory-cart-count="3"', false)
            ->call('removeSelected', $second)
            ->assertSet('selected', [
                $first => ['requested_qty' => 5],
                $third => ['requested_qty' => 1],
            ]);
    } finally {
        DB::purge('sqlite');
    }
});
