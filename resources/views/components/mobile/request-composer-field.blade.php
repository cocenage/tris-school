@props(['label', 'value' => '', 'placeholder', 'sheet'])
<button type="button" data-sheet-open="tris-sheet-{{ $sheet }}" aria-controls="tris-sheet-{{ $sheet }}" aria-expanded="false" aria-haspopup="dialog"
    {{ $attributes->class(['tris-mobile-press flex min-h-[60px] w-full items-center gap-3 border-b border-[#EEEEEE] text-left']) }}>
    <span class="shrink-0 text-[14px] text-[#777777]">{{ $label }}</span>
    <span @class(['min-w-0 flex-1 break-words text-right text-[15px] font-medium leading-5', 'text-[#858585]' => blank($value), 'text-[#2A1F1A]' => filled($value)])>{{ filled($value) ? $value : $placeholder }}</span>
    <x-heroicon-o-chevron-down class="size-4 shrink-0 text-[#777777]" />
</button>
