@props(['href', 'icon', 'label', 'badge' => '', 'navigate' => true])
<a href="{{ $href }}" @if($navigate) wire:navigate @endif {{ $attributes->class(['tris-mobile-press flex min-h-14 items-center gap-3 py-3 text-[15px]']) }}>
    <x-dynamic-component :component="'heroicon-o-'.$icon" class="size-5 shrink-0 text-[#777777]" />
    <span class="min-w-0 flex-1 break-words">{{ $label }}</span>
    @if(filled($badge ?? null))<span class="rounded-full bg-[#2A1F1A] px-2 py-1 text-[11px] text-white">{{ $badge }}</span>@endif
    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
</a>
