@props(['items' => [], 'options' => [], 'selected' => [], 'resetAction' => null])
@php
    $activeCategories = array_intersect_key($options, array_flip($selected));
@endphp
@if($items || $activeCategories)
    <div x-data="{ expanded: false }" {{ $attributes->class(['min-w-0']) }} role="group" aria-label="Применённые фильтры">
        <div class="flex justify-end">
            <button type="button" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded.toString()"
                class="tris-mobile-press inline-flex min-h-8 items-center gap-1.5 px-1 text-[13px] font-medium leading-5 text-[#777777]">
                <span>С учётом фильтров</span>
                <x-heroicon-o-chevron-down class="size-3.5 shrink-0 transition-transform motion-reduce:transition-none" x-bind:class="{ 'rotate-180': expanded }" aria-hidden="true"/>
            </button>
        </div>
        <div x-show="expanded" x-cloak class="space-y-0.5 px-1 pb-1 pt-1">
            @foreach($activeCategories as $key => $label)
                <div wire:key="applied-category-{{ sha1((string) $key) }}" class="flex min-h-9 items-center gap-3">
                    <span class="min-w-0 flex-1 break-words text-[14px] leading-5 text-[#555555]">{{ $label }}</span>
                    <button type="button" wire:click="toggleCategory(@js((string) $key))" aria-label="Снять фильтр: {{ $label }}"
                        class="tris-mobile-press grid size-9 shrink-0 place-items-center text-[#777777]">
                        <x-heroicon-o-x-mark class="size-4" aria-hidden="true"/>
                    </button>
                </div>
            @endforeach
            @foreach($items as $key => $item)
                <div wire:key="applied-filter-{{ $key }}" class="flex min-h-9 items-center gap-3">
                    <span class="min-w-0 flex-1 break-words text-[14px] leading-5 text-[#555555]">{{ $item['label'] }}</span>
                    <button type="button" wire:click="{{ $item['action'] }}" aria-label="{{ $item['aria'] ?? 'Снять фильтр: '.$item['label'] }}"
                        class="tris-mobile-press grid size-9 shrink-0 place-items-center text-[#777777]">
                        <x-heroicon-o-x-mark class="size-4" aria-hidden="true"/>
                    </button>
                </div>
            @endforeach
            @if($resetAction && count($items) + count($activeCategories) > 1)
                <button type="button" wire:click="{{ $resetAction }}" class="tris-mobile-press min-h-9 text-[13px] font-medium text-[#777777]">Сбросить фильтры</button>
            @endif
        </div>
    </div>
@endif
