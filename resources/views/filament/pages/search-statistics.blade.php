<x-filament-panels::page>
    @php
        $stats = $this->statistics;
        $cards = [
            ['label' => 'Поисковых запросов', 'value' => $stats['total']],
            ['label' => 'Нашли результаты', 'value' => $stats['found']],
            ['label' => 'Без результатов', 'value' => $stats['empty_rate'] === null ? '—' : $stats['empty_rate'].'%', 'note' => $stats['empty'].' запросов'],
            ['label' => 'Среднее время поиска', 'value' => $stats['average_ms'] === null ? '—' : $stats['average_ms'].' мс'],
            ['label' => 'Ошибки поиска', 'value' => $stats['errors']],
        ];
    @endphp
    <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-500 dark:text-gray-400">Серверные запросы при вводе текста; переключения категорий и предпросмотр ролей не учитываются.</p>
            <label class="flex items-center gap-2 text-sm">
                Период
                <select wire:model.live="period" aria-label="Период статистики поиска" class="rounded-xl border border-gray-300 bg-white px-3 py-2 dark:border-gray-700 dark:bg-gray-900">
                    <option value="7">7 дней</option>
                    <option value="30">30 дней</option>
                    <option value="90">90 дней</option>
                </select>
            </label>
        </div>
        @if(!$stats['available'])
            <x-filament::section>
                <p class="text-sm text-gray-500">Статистика пока недоступна. Проверьте миграции и подключение базы аналитики.</p>
            </x-filament::section>
        @else
            <div class="grid grid-cols-2 gap-3 xl:grid-cols-5">
                @foreach($cards as $card)
                    <x-filament::section>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $card['label'] }}</p>
                        <p class="mt-2 text-2xl font-semibold tabular-nums">{{ $card['value'] }}</p>
                        @if(isset($card['note']))
                            <p class="mt-1 text-xs text-gray-500">{{ $card['note'] }}</p>
                        @endif
                    </x-filament::section>
                @endforeach
            </div>
            <div class="grid gap-4 xl:grid-cols-2">
                @foreach([
                    ['title' => 'Популярные запросы', 'rows' => $stats['popular']],
                    ['title' => 'Что не нашли', 'rows' => $stats['missing']],
                    ['title' => 'Категории в начале выдачи', 'rows' => $stats['groups']],
                    ['title' => 'Запросы по ролям', 'rows' => $stats['roles']],
                ] as $section)
                    <x-filament::section>
                        <x-slot name="heading">{{ $section['title'] }}</x-slot>
                        <div class="divide-y divide-gray-200 dark:divide-gray-700">
                            @forelse($section['rows'] as $row)
                                <div class="flex items-start justify-between gap-3 py-2 text-sm">
                                    <span class="min-w-0 break-words">{{ $row['label'] }}</span>
                                    <span class="shrink-0 font-semibold tabular-nums">{{ $row['total'] }}</span>
                                </div>
                            @empty
                                <p class="py-4 text-sm text-gray-500">Нет данных за период.</p>
                            @endforelse
                        </div>
                    </x-filament::section>
                @endforeach
            </div>
            <p class="text-xs text-gray-500">Время измеряется на сервере, без задержки сети. Категории отражают порядок выдачи, а не клики. Текст запросов с очевидными идентификаторами скрыт; ID сотрудников не сохраняются. Срок хранения — 90 дней.</p>
        @endif
    </div>
</x-filament-panels::page>
