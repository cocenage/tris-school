<x-filament-panels::page>
    <div class="max-w-xl space-y-4 rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
        <div>
            <h2 class="text-lg font-semibold">Маршрутизация заявок</h2>
            <p class="mt-1 text-sm text-gray-500">Новые заявки попадают в планер основного. В выходной или отпуск основного заявки получит подменный.</p>
        </div>
        @if(\App\Services\Forms\RequestWorkflowService::available())
            <form wire:submit="save" class="space-y-3">
                <label for="request-responsible" class="block text-sm font-medium">Основной</label>
                <select id="request-responsible" wire:model="responsible" class="w-full rounded-xl border border-gray-300 bg-white p-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                    <option value="">Выберите ответственного</option>
                    @foreach($this->people as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                </select>
                @error('responsible')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                <label for="request-backup" class="block text-sm font-medium">Подменный</label>
                <select id="request-backup" wire:model="backup" class="w-full rounded-xl border border-gray-300 bg-white p-3 text-gray-900 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                    <option value="">Выберите подменного</option>
                    @foreach($this->people as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                </select>
                @error('backup')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                @if($this->people->isEmpty())
                    <p class="text-sm text-gray-500">Нет сотрудников с доступом ко всем типам заявок.</p>
                @endif
                <x-filament::button type="submit" wire:loading.attr="disabled">Сохранить</x-filament::button>
            </form>
        @else
            <p class="text-sm text-gray-500">Настройки станут доступны после миграции заявок.</p>
        @endif
    </div>
</x-filament-panels::page>
