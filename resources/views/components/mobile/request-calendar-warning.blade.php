@props(['title', 'ref', 'model', 'message', 'adminUrl' => null])

<div wire:key="calendar-warning-{{ $ref }}" x-data="{ modalOpen: @entangle($model).live }">
    <x-ui.modal x-model="modalOpen" compact>
        <div class="p-5" role="dialog" aria-modal="true" aria-labelledby="{{ $ref }}-title">
            <h2 id="{{ $ref }}-title" class="text-[22px] font-semibold leading-[1.2] tracking-[-0.035em] text-[#2A1F1A]">{{ $title }}</h2>
            <p class="mt-2 text-[15px] leading-[1.45] text-[#777777]">{{ $message }}</p>
            <div class="mt-5 flex items-center justify-end gap-2">
                @if(filled($adminUrl))
                    <button type="button" x-on:click="modalOpen = false" class="tris-mobile-press min-h-11 shrink-0 rounded-full bg-[#EAEAEA] px-4 text-[14px] font-medium text-[#2A1F1A]">Закрыть</button>
                    <a href="{{ $adminUrl }}" target="_blank" rel="noopener noreferrer"
                        class="tris-action-primary flex min-h-11 min-w-0 items-center justify-center rounded-full px-4 text-center text-[14px] font-medium text-[#183C61]"
                        style="background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%)">Написать админу</a>
                @else
                    <button type="button" x-on:click="modalOpen = false" class="tris-mobile-press min-h-11 rounded-full bg-[#EAEAEA] px-5 text-[14px] font-medium text-[#2A1F1A]">Понятно</button>
                @endif
            </div>
        </div>
    </x-ui.modal>
</div>
