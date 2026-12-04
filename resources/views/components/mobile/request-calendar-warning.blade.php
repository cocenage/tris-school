@props(['title', 'ref', 'model', 'message', 'adminUrl' => null])

<x-mobile.bottom-sheet :title="$title" :ref="$ref" compact-typography wire:ignore.self data-sheet-native-scroll
    x-data="{ sheetOpen: @entangle($model).live }"
    x-effect="if (sheetOpen && !$el.open) {
        $el.dispatchEvent(new CustomEvent('tris-sheet-open', { bubbles: true }));
        if (!$el.open) $el.showModal();
    } else if (!sheetOpen && $el.open) { $el.close(); }"
    x-on:close.self="sheetOpen = false">
    <div class="pb-2 text-center">
        <img src="{{ asset('images/warning.webp') }}" alt="" class="mx-auto my-2 h-[125px] w-full object-contain" />
        <p class="mx-auto mt-3 max-w-[320px] text-[15px] leading-6 text-[#555555]">{{ $message }}</p>
    </div>
    <x-slot:footer>
        <div @class(['grid gap-2', 'grid-cols-2' => filled($adminUrl)])>
            <button type="button" data-sheet-close class="tris-mobile-press min-h-12 rounded-full bg-[#EAEAEA] px-4 text-[14px] font-semibold text-[#2A1F1A]">Закрыть</button>
            @if(filled($adminUrl))
                <a href="{{ $adminUrl }}" target="_blank" rel="noopener noreferrer"
                    class="tris-action-primary flex min-h-12 items-center justify-center rounded-full px-3 text-center text-[14px] font-semibold text-[#183C61]"
                    style="background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%)">Написать админу</a>
            @endif
        </div>
    </x-slot:footer>
</x-mobile.bottom-sheet>
