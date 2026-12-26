<x-filament-panels::page>
    @php($stats = $this->statistics)
    <div class="space-y-4">
        <label class="flex items-center gap-3 text-sm">
            Период
            <select wire:model.live="period" class="rounded-xl border-gray-300 dark:border-gray-700 dark:bg-gray-900">
                <option value="7">7 дней</option>
                <option value="30">30 дней</option>
                <option value="90">90 дней</option>
            </select>
        </label>
        <x-filament::section>
            <x-slot name="heading">Чаепития</x-slot>
            <p class="mb-3 text-sm text-gray-500">По дате создания встречи.</p>
            @forelse($stats['tea'] as $row)
                <div class="border-b border-gray-200 py-3 dark:border-gray-700">
                    <strong>{{ $row->category ?? 'Без категории' }}</strong>
                    <p class="text-sm">Создано {{ $row->total }} · Отправлено {{ $row->submitted }} · Подтверждено гостем {{ $row->confirmed }}</p>
                </div>
            @empty
                <p>За период встреч нет.</p>
            @endforelse
        </x-filament::section>
        <x-filament::section>
            <x-slot name="heading">Посещения и действия</x-slot>
            @unless($stats['available'])
                <p>Таблица событий ещё не создана.</p>
            @else
                <p>Посещения {{ $stats['totals']->get('view', 0) }} · Действия {{ $stats['totals']->get('action', 0) }}</p>
                <p class="my-3 text-sm text-gray-500">Учитываются запросы именованных разделов и действий. Внутренние действия Livewire пока не учитываются.</p>
                @foreach($stats['routes'] as $row)
                    <div class="flex flex-wrap justify-between gap-2 border-b border-gray-200 py-2 text-sm dark:border-gray-700">
                        <span>{{ $row->route }} · {{ $row->kind === 'view' ? 'Посещение' : 'Действие' }}</span>
                        <span>{{ $row->total }} · Пользователей {{ $row->users }}</span>
                    </div>
                @endforeach
            @endunless
        </x-filament::section>
    </div>
</x-filament-panels::page>
