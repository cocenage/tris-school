@props(['count' => 0, 'label' => 'Фильтры'])
<button type="button" aria-label="{{ $label }}{{ $count > 0 ? ', применено: '.$count : '' }}" {{ $attributes->class(['tris-mobile-press tris-mobile-filter-button relative flex h-[48px] shrink-0 items-center justify-center gap-1.5 rounded-full bg-white text-[#777777]', 'w-[48px]' => $count <= 0, 'min-w-[48px] px-3 tris-mobile-filter-selected' => $count > 0]) }}>
    <x-heroicon-o-adjustments-horizontal class="size-[22px] shrink-0" />
    @if($count > 0)<span class="text-[13px] font-semibold tabular-nums" aria-hidden="true">{{ $count }}</span>@endif
</button>
