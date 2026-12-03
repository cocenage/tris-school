@props(['message' => null])
<x-mobile.bottom-sheet title="Заявка отправлена" ref="requestSuccess" compact-typography wire:ignore.self data-sheet-native-scroll
    x-data="{ sheetOpen: @entangle('successSheetOpen').live }"
    x-effect="if (sheetOpen && !$el.open) {
        $el.dispatchEvent(new CustomEvent('tris-sheet-open', { bubbles: true }));
        if (!$el.open) $el.showModal();
    } else if (!sheetOpen && $el.open) { $el.close(); }"
    x-on:close.self="sheetOpen = false">
    <div class="pb-2 text-center text-[#2A1F1A]">
        <img src="{{ asset('images/success.webp') }}" alt="" class="mx-auto my-3 h-[140px] w-full object-contain" />
        @if(filled($message))
            <p class="mx-auto mt-3 max-w-[300px] text-[15px] leading-6 text-[#555555]">{{ $message }}</p>
        @endif
        <p class="mx-auto mt-2 max-w-[300px] text-[14px] leading-5 text-[#777777]">Ответ появится в разделе «Заявки».</p>
    </div>
    <x-slot:footer>
        <div class="grid grid-cols-2 gap-2">
            <button type="button" data-sheet-close class="tris-mobile-press min-h-12 rounded-full bg-[#EAEAEA] px-4 text-[14px] font-semibold text-[#2A1F1A]">Закрыть</button>
            <a href="{{ route('page-applications') }}" @if(app()->environment('mobiledev')) wire:navigate @endif
                x-on:click="sheetOpen = false"
                class="tris-action-primary flex min-h-12 items-center justify-center rounded-full px-4 text-[14px] font-semibold text-[#183C61]"
                style="background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%)">К заявкам</a>
        </div>
    </x-slot:footer>
</x-mobile.bottom-sheet>
