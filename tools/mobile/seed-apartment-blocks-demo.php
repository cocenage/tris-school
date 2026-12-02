<?php

// Only for the existing synthetic Milano 24 in the isolated mobile development DB.
use App\Models\Apartment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

(function (): void {
    $expected = realpath(storage_path('app/mobile-dev/primary.sqlite'));
    $configured = config('database.connections.sqlite.database');
    if (!app()->environment('mobiledev') || config('app.url') !== 'http://127.0.0.1:8765'
        || config('database.default') !== 'sqlite' || !$expected
        || !is_string($configured) || realpath($configured) !== $expected
        || config('database.connections.sqlite.url')) {
        throw new RuntimeException('Refusing to seed outside isolated TRIS mobiledev SQLite.');
    }

    $actual = collect(DB::select('PRAGMA database_list'))->firstWhere('name', 'main');
    if (!$actual || realpath($actual->file) !== $expected) {
        throw new RuntimeException('Unexpected active database file.');
    }

    if (!Schema::hasColumns('apartment_information_sections', ['blocks', 'is_pinned'])) {
        throw new RuntimeException('Apply the apartment blocks and pin migrations first.');
    }

    $apartment = Apartment::where('code', 'TRIS-QA-APARTMENT-24')->sole();
    if ($apartment->name !== 'Milano 24 · DEMO') {
        throw new RuntimeException('Unexpected demo apartment name.');
    }

    $block = fn (string $type, array $data) => ['type' => $type, 'data' => $data];
    $facts = fn (array $pairs) => array_map(fn ($label, $value) => ['label' => $label, 'value' => $value], array_keys($pairs), array_values($pairs));
    $checklist = fn (array $items) => array_map(fn ($text) => ['text' => $text], $items);

    DB::transaction(function () use ($apartment, $block, $facts, $checklist) {
        $put = function (string $type, string $title, array $blocks, int $order, bool $pin = false) use ($apartment): void {
            $apartment->informationSections()->updateOrCreate(['type' => $type, 'title' => $title], [
                'content' => '', 'blocks' => $blocks, 'sort_order' => $order,
                'is_visible' => true, 'is_pinned' => $pin,
            ]);
        };

        $put('general', 'Паспорт квартиры', [
            $block('facts', ['items' => $facts([
                'Площадь' => '62 м²', 'Комнат' => '2', 'Спальных мест' => '4',
                'Санузлов' => '1', 'Этаж' => '3', 'Лифт' => 'Есть',
            ])]),
        ], 10);

        $put('keys', 'Ключи', [
            $block('facts', ['items' => $facts(['Рабочий комплект' => '№ 1', 'Резервный комплект' => '№ 2'])]),
            $block('warning', ['title' => 'После уборки', 'content' => 'Вернуть комплект в назначенное место. Это демонстрационная инструкция.']),
        ], 20, true);

        $put('wifi', 'Wi-Fi', [
            $block('facts', ['items' => $facts(['Сеть' => 'TRIS-DEMO', 'Пароль' => 'DEMO-ONLY'])]),
            $block('text', ['content' => 'Условные значения, не действующие реквизиты.']),
        ], 30, true);

        $put('laundry', 'Текстиль', [
            $block('inventory', ['title' => 'Комплектация', 'items' => [
                ['name' => 'Двуспальные комплекты', 'quantity' => '2', 'note' => 'Верхнее отделение шкафа'],
                ['name' => 'Односпальные комплекты', 'quantity' => '2'],
                ['name' => 'Большие полотенца', 'quantity' => '4'],
                ['name' => 'Малые полотенца', 'quantity' => '4'],
                ['name' => 'Коврик для ванной', 'quantity' => '1'],
            ]]),
            $block('warning', ['title' => 'Важно', 'content' => 'Не оставлять влажный текстиль в шкафу.']),
        ], 70);

        $put('supplies', 'Инвентарь и расходники', [
            $block('inventory', ['items' => [
                ['name' => 'Пылесос', 'quantity' => '1', 'note' => 'Шкаф в прихожей'],
                ['name' => 'Швабра', 'quantity' => '1'],
                ['name' => 'Мешки для мусора', 'quantity' => '2 рулона'],
                ['name' => 'Микрофибра', 'quantity' => '4'],
            ]]),
            $block('checklist', ['title' => 'Перед выходом', 'items' => $checklist([
                'Проверить остатки расходников', 'Убрать инвентарь на место',
            ])]),
        ], 80);

        $put('appliances', 'Техника и оборудование', [
            $block('text', ['title' => 'Кофемашина', 'content' => 'Пример структуры инструкции. Для настоящего оборудования использовать инструкцию конкретной модели.']),
            $block('steps', ['title' => 'После уборки', 'items' => [
                ['title' => 'Очистить поддон', 'text' => 'Действовать согласно инструкции производителя.'],
                ['title' => 'Проверить резервуар', 'text' => 'Оставить оборудование в установленном состоянии.'],
            ]]),
            $block('warning', ['content' => 'При неисправности сообщить супервайзеру.']),
        ], 40, true);

        $put('cleaning', 'Особенности уборки', [
            $block('checklist', ['title' => 'Перед выходом', 'items' => $checklist([
                'Проверить духовку и холодильник', 'Протереть душевое стекло', 'Проверить комплектность белья',
                'Убрать инвентарь', 'Сделать обязательные фотографии',
            ])]),
        ], 90);

        $put('warnings', 'Важно', [
            $block('warning', ['content' => 'Не использовать абразивные губки на стекле и нержавеющей стали. Не перемещать оборудование без согласования.']),
        ], 50);

        foreach ($apartment->informationSections()->where('type', 'room')->get() as $room) {
            $items = $room->attachments()->pluck('id')->all();
            $blocks = [];
            if ($items !== []) {
                $blocks[] = $block('gallery', ['title' => 'Как должно выглядеть', 'attachment_ids' => $items]);
            }
            if (filled($room->content)) {
                $blocks[] = $block('text', ['content' => $room->content]);
            } else {
                $blocks = [...$blocks, ...collect($room->blocks ?? [])->where('type', 'text')->values()->all()];
            }
            $blocks[] = $block('checklist', ['title' => 'Перед завершением', 'items' => $checklist([
                'Сверить помещение с эталоном', 'Проверить комплектность', 'Сообщить о повреждениях',
            ])]);
            $room->update(['content' => '', 'blocks' => $blocks]);
        }
    });

    echo "Structured demo ready: ".route('page-apartments.show', $apartment).PHP_EOL;
})();
