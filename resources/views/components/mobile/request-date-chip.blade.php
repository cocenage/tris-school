@props(['label', 'action'])

<button type="button" wire:click="{{ $action }}" aria-label="Убрать: {{ $label }}"
    {{ $attributes->class(['tris-mobile-press inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-full bg-[#EAEAEA] px-3 text-[14px] font-medium leading-none text-[#2A1F1A]']) }}>
    <span>{{ $label }}</span>
    <x-heroicon-o-x-mark class="size-4 shrink-0 text-[#777777]" aria-hidden="true" />
</button>
