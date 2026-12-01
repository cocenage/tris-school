@props(['items' => [], 'options' => [], 'selected' => [], 'resetAction' => null])
@php
    $activeCategories = array_intersect_key($options, array_flip($selected));
@endphp
@if($items || $activeCategories)
    <div {{ $attributes->class(['flex flex-wrap items-center gap-[5px]']) }} role="group" aria-label="Применённые фильтры">
        @foreach($activeCategories as $key => $label)
            <button type="button" wire:key="applied-category-{{ sha1((string) $key) }}" wire:click="toggleCategory(@js((string) $key))"
                aria-label="Снять фильтр: {{ $label }}" class="tris-mobile-press inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-left text-[13px] font-medium leading-5 text-[#2A1F1A]">
                <span class="min-w-0 break-words">{{ $label }}</span><x-heroicon-o-x-mark class="size-4 shrink-0 text-[#777777]" aria-hidden="true"/>
            </button>
        @endforeach
        @foreach($items as $key => $item)
            <button type="button" wire:key="applied-filter-{{ $key }}" wire:click="{{ $item['action'] }}"
                aria-label="{{ $item['aria'] ?? 'Снять фильтр: '.$item['label'] }}" class="tris-mobile-press inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-left text-[13px] font-medium leading-5 text-[#2A1F1A]">
                <span class="min-w-0 break-words">{{ $item['label'] }}</span><x-heroicon-o-x-mark class="size-4 shrink-0 text-[#777777]" aria-hidden="true"/>
            </button>
        @endforeach
        @if($resetAction && count($items) + count($activeCategories) > 1)
            <button type="button" wire:click="{{ $resetAction }}" class="tris-mobile-press min-h-9 px-2 text-[13px] font-medium text-[#777777]">Сбросить</button>
        @endif
    </div>
@endif
