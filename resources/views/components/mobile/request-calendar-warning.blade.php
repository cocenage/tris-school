@props(['title', 'ref', 'model', 'message', 'adminUrl' => null])

<div wire:key="calendar-warning-{{ $ref }}" x-data="{ modalOpen: @entangle($model).live }">
    <x-ui.modal x-model="modalOpen">
        <div class="p-5 pt-14 text-center">
            <img src="{{ asset('images/warning.webp') }}" alt="" class="mx-auto h-[115px] w-full object-contain" />
            <h2 class="mt-4 text-[22px] font-semibold leading-tight tracking-[-0.035em] text-[#2A1F1A]">{{ $title }}</h2>
            <p class="mx-auto mt-3 max-w-[320px] text-[15px] leading-6 text-[#555555]">{{ $message }}</p>
            <div class="mt-6 grid gap-2">
                @if(filled($adminUrl))
                    <a href="{{ $adminUrl }}" target="_blank" rel="noopener noreferrer"
                        class="tris-action-primary flex min-h-12 items-center justify-center rounded-full px-4 text-center text-[14px] font-semibold text-[#183C61]"
                        style="background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%)">Написать админу</a>
                @endif
                <button type="button" x-on:click="modalOpen = false" class="tris-mobile-press min-h-12 rounded-full bg-[#EAEAEA] px-4 text-[14px] font-semibold text-[#2A1F1A]">{{ filled($adminUrl) ? 'Закрыть' : 'Понятно' }}</button>
            </div>
        </div>
    </x-ui.modal>
</div>
