@props(['count' => 0, 'label' => 'Фильтры'])
<button type="button" aria-label="{{ $label }}" {{ $attributes->class(['tris-mobile-press tris-mobile-filter-button relative grid size-[48px] shrink-0 place-items-center rounded-full bg-white text-[#777777]', 'tris-mobile-filter-selected' => $count > 0]) }}>
    <x-heroicon-o-adjustments-horizontal class="size-[22px]" />
</button>
