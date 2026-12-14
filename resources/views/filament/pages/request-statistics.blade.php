<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit="apply" class="flex flex-wrap items-end gap-4">
            <label class="block text-sm">С
                <input type="date" wire:model="from" class="block rounded-lg border-gray-300 dark:bg-gray-800" required>
            </label>
            <label class="block text-sm">По
                <input type="date" wire:model="to" class="block rounded-lg border-gray-300 dark:bg-gray-800" required>
            </label>
            <x-filament::button type="submit">Показать</x-filament::button>
        </form>
        @error('range')<p class="mt-2 text-sm text-danger-600">{{ $message }}</p>@enderror
        <p class="mt-3 text-sm text-gray-500">Период создания заявки, время Рима. Показывается её текущий результат, а не количество нажатий кнопок. Версии решений считаются отдельно.</p>
    </x-filament::section>
    @if($report)
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            @foreach(['total'=>'Всего заявок','open'=>'Ожидают / в работе','approved'=>'Одобрено','partial'=>'Частично одобрено','rejected'=>'Отказано','reviewed'=>'Рассмотрено / закрыто','other'=>'Другие статусы','versions'=>'Записи решений'] as $key => $label)
                <x-filament::section>
                    <div class="text-sm text-gray-500">{{ $label }}</div>
                    <div class="mt-2 text-2xl font-bold">{{ $report['totals'][$key] }}</div>
                </x-filament::section>
            @endforeach
        </div>
        <x-filament::section heading="По типам">
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead><tr class="border-b border-gray-200 dark:border-gray-700">
                        @foreach(['Тип','Всего','Открыто','Одобрено','Частично','Отказано','Рассмотрено / закрыто','Другие','Версии'] as $heading)
                            <th class="p-3 whitespace-nowrap">{{ $heading }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                    @foreach($report['rows'] as $row)
                        <tr class="border-b border-gray-100 dark:border-gray-800">
                            <td class="p-3 whitespace-nowrap"><a class="text-primary-600 font-medium" href="{{ $row['url'] }}">{{ $row['label'] }}</a></td>
                            @foreach(['total','open','approved','partial','rejected','reviewed','other','versions'] as $key)
                                <td class="p-3">{{ $row[$key] }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
        <x-filament::section heading="Причины отказов и ограничений">
            <p class="text-sm text-gray-500 mb-4">Текущие причины, до 10 самых частых в каждом типе. Даты и позиции считаются отдельно; их нельзя складывать с количеством заявок. Исторический отказ без причины не выдумывается.</p>
            @foreach($report['rows'] as $row)
                @if($row['reason_total'] > 0)
                    <div class="mb-5">
                        <h3 class="font-semibold">{{ $row['label'] }} · {{ $row['reason_total'] }} ({{ $row['reason_unit'] }})</h3>
                        <ul class="mt-2 space-y-1">
                            @foreach($row['reasons'] as $reason)
                                <li class="flex justify-between gap-4"><span class="break-words">{{ $reason['reason'] }}</span><strong>{{ $reason['count'] }}</strong></li>
                            @endforeach
                            @if($row['without_reason'])
                                <li class="text-warning-600">Причина отсутствует: {{ $row['without_reason'] }}</li>
                            @endif
                        </ul>
                    </div>
                @endif
            @endforeach
            @if(collect($report['rows'])->sum('reason_total') === 0)
                <p class="text-gray-500">За выбранный период нет текущих отказов или ограничений.</p>
            @endif
        </x-filament::section>
        <x-filament::section heading="Вложения: нужна проверка ({{ $report['issue_count'] }})">
            <p class="mb-3 text-sm text-gray-500">Все незавершённые проблемные синхронизации, независимо от периода. До 20 последних.</p>
            @forelse($report['issues'] as $issue)
                <div class="py-2 border-b border-gray-100 dark:border-gray-800">
                    <a class="text-primary-600" href="{{ $issue['url'] }}">{{ $issue['label'] }} · заявка №{{ $issue['id'] }}</a>
                    <small class="block text-gray-500">{{ [
                        'source_unconfirmed' => 'Исходная сводка не подтверждена.',
                        'destination_changed' => 'Изменилась тема или чат.',
                        'file_missing' => 'Оригинал файла не найден.',
                        'upload_unconfirmed' => 'Отправка не подтверждена; проверьте тему в Telegram.',
                        'uploads_pending' => 'Не все файлы доставлены.',
                        'request_missing' => 'Заявка не найдена.',
                    ][$issue['error']] ?? 'Требуется проверка доставки.' }}</small>
                </div>
            @empty<p class="text-gray-500">Нет проблемных синхронизаций.</p>@endforelse
        </x-filament::section>
    @endif
</x-filament-panels::page>
