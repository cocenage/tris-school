@props(['title', 'ref', 'model', 'options', 'selected'])
<x-mobile.bottom-sheet :title="$title" :ref="$ref" compact-typography wire:ignore.self data-sheet-native-scroll>
    <div class="divide-y divide-[#EEEEEE]">
        @foreach($options as $value => $label)
            <button type="button" wire:key="{{ $ref }}-{{ sha1((string) $value) }}" x-on:click="$wire.$set(@js($model), @js((string) $value)); $el.closest('dialog').close()"
                aria-pressed="{{ (string) $selected === (string) $value ? 'true' : 'false' }}" class="tris-mobile-press flex min-h-14 w-full items-center justify-between gap-3 text-left text-[15px] font-medium">
                <span>{{ $label }}</span>
                @if((string) $selected === (string) $value)<x-heroicon-o-check class="size-5 shrink-0" />@endif
            </button>
        @endforeach
    </div>
</x-mobile.bottom-sheet>
