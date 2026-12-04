@props(['variantKey' => null, 'quantity' => 1])

<div {{ $attributes->class(['inline-flex shrink-0 items-center gap-1']) }}>
    <button type="button" aria-label="Уменьшить" class="tris-mobile-press grid size-9 shrink-0 place-items-center rounded-full bg-[#EAEAEA]"
        @if($variantKey !== null) wire:click="decrement('{{ $variantKey }}')" @else x-on:click="quantity=Math.max(1,quantity-1)" @endif>−</button>
    @if($variantKey !== null)
        <input type="number" min="1" max="999" inputmode="numeric" aria-label="Количество"
            wire:key="inventory-qty-{{ $variantKey }}-{{ $quantity }}" value="{{ $quantity }}"
            wire:change="setQuantity('{{ $variantKey }}', $event.target.value)"
            class="h-9 w-12 shrink-0 appearance-none rounded-full border-0 bg-[#F5F5F5] p-0 text-center text-[14px] leading-9 tabular-nums shadow-none outline-none focus:ring-0 [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none">
    @else
        <span class="h-9 w-12 shrink-0 rounded-full bg-[#F5F5F5] text-center text-[14px] leading-9 tabular-nums" x-text="quantity"></span>
    @endif
    <button type="button" aria-label="Увеличить" class="tris-mobile-press grid size-9 shrink-0 place-items-center rounded-full bg-[#EAEAEA]"
        @if($variantKey !== null) wire:click="increment('{{ $variantKey }}')" @else x-on:click="quantity=Math.min(999,quantity+1)" @endif>+</button>
</div>
