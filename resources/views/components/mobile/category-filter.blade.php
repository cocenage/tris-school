@props(['options', 'selected' => [], 'toggleAction' => 'toggleCategory', 'resetAction' => 'resetCategories', 'compact' => false])
<div role="group" aria-label="Категории" {{ $attributes->class(['flex flex-wrap', 'gap-[5px]' => $compact, 'gap-2' => !$compact]) }}>
    <button type="button" wire:click="{{ $resetAction }}" aria-pressed="{{ empty($selected) ? 'true' : 'false' }}"
        @class(['tris-mobile-press inline-flex items-center rounded-full text-[14px] font-medium', 'h-9 px-[14px] leading-none' => $compact, 'min-h-11 px-4 py-2.5 leading-5' => !$compact, 'bg-[#2A1F1A] text-white' => empty($selected), 'bg-[#F2F2F2] text-[#555555]' => !empty($selected)])>

        Все
    </button>
    @foreach($options as $value => $label)
        @php($active = in_array($value, $selected, true))
        <button type="button" wire:key="category-filter-{{ $value }}" wire:click="{{ $toggleAction }}(@js($value))"
            aria-pressed="{{ $active ? 'true' : 'false' }}"
            @class(['tris-mobile-press inline-flex items-center rounded-full text-[14px] font-medium', 'h-9 px-[14px] leading-none' => $compact, 'min-h-11 px-4 py-2.5 leading-5' => !$compact, 'bg-[#2A1F1A] text-white' => $active, 'bg-[#F2F2F2] text-[#555555]' => !$active])>

            {{ $label }}
        </button>
    @endforeach
</div>
