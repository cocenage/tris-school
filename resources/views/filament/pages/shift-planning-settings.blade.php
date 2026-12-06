<x-filament-panels::page>
    @if (!\App\Services\Tasks\ShiftPlanningTaskService::ready())
        <x-filament::section>Настройки доступны после миграции базы данных.</x-filament::section>
    @else
        <form wire:submit="save" class="space-y-4">
            <x-filament::section heading="Регулярная задача">
                <label class="flex items-center gap-3">
                    <input type="checkbox" wire:model.live="enabled" class="rounded border-gray-300 text-primary-600">
                    <span>Автоматическое создание задачи</span>
                </label>
                <p class="mt-3 text-sm text-gray-500">Каждый день создаётся одна общая задача на планирование завтрашней смены. Достаточно одного исполнителя.</p>
            </x-filament::section>
            <x-filament::section heading="Исполнители">
                <div class="space-y-3">
                    @forelse ($this->people as $person)
                        <label wire:key="shift-assignee-{{ $person->id }}" class="flex items-center gap-3">
                            <input type="checkbox" wire:model="assigneeIds" value="{{ $person->id }}" class="rounded border-gray-300 text-primary-600">
                            <span>{{ $person->name }} <span class="text-sm text-gray-500">· {{ $person->role === 'admin' ? 'Администратор' : 'Супервизор' }}</span></span>
                        </label>
                    @empty
                        <p class="text-sm text-gray-500">Нет доступных сотрудников.</p>
                    @endforelse
                    @error('assignee_ids') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @foreach($errors->get('assignee_ids.*') as $messages)
                        @foreach($messages as $message)<p class="text-sm text-danger-600">{{ $message }}</p>@endforeach
                    @endforeach
                </div>
            </x-filament::section>
            <x-filament::button type="submit" wire:loading.attr="disabled">Сохранить настройки</x-filament::button>
            <x-filament::button tag="a" :href="route('page-shift-plan')" color="gray">Открыть план</x-filament::button>
        </form>
    @endif
</x-filament-panels::page>
