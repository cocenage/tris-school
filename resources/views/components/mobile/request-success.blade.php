@props(['message' => null])
<div x-data="{ sheetOpen: @entangle('successSheetOpen').live }">
    <x-ui.bottom-sheet x-model="sheetOpen" flat>
        <div class="px-5 pb-[max(20px,env(safe-area-inset-bottom))] pt-4 text-[#2A1F1A]">
            <div class="flex items-center gap-3">
                <span class="grid size-12 shrink-0 place-items-center rounded-[18px] bg-[#EAF7EF] text-[#1F7A45]"><x-heroicon-o-check class="size-6" /></span>
                <h2 class="text-[24px] font-semibold leading-[1.2] tracking-[-0.035em]">Заявка отправлена</h2>
            </div>
            @if(filled($message))
                <p class="mt-4 text-[15px] leading-6 text-[#555555]">{{ $message }}</p>
            @endif
            <p class="mt-2 text-[14px] leading-5 text-[#777777]">Ответ появится в разделе «Заявки».</p>
            <div class="mt-6 grid grid-cols-2 gap-2">
                <button type="button" x-on:click="sheetOpen = false" class="tris-mobile-press min-h-12 rounded-full bg-[#EAEAEA] px-4 text-[14px] font-medium text-[#2A1F1A]">Закрыть</button>
                <a href="{{ route('page-applications') }}" @if(app()->environment('mobiledev')) wire:navigate @endif x-on:click="sheetOpen = false" class="tris-mobile-press flex min-h-12 items-center justify-center rounded-full bg-[#2A1F1A] px-4 text-[14px] font-medium text-white">К заявкам</a>
            </div>
        </div>
    </x-ui.bottom-sheet>
</div>
