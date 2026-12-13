@props(['title', 'ref', 'model', 'message', 'adminUrl' => null, 'confirmAction' => null, 'confirmLabel' => 'Подтвердить', 'adminLinkLabel' => null])

<dialog wire:key="calendar-warning-{{ $ref }}" wire:ignore.self
    x-data="{ modalOpen: @entangle($model).live }"
    x-effect="if (modalOpen && !$el.open) $el.showModal(); else if (!modalOpen && $el.open) $el.close()"
    x-on:close.self="modalOpen = false"
    x-on:cancel.prevent="$el.close()"
    x-on:click.self="$el.close()"
    aria-labelledby="{{ $ref }}-title" aria-describedby="{{ $ref }}-message"
    class="fixed inset-0 m-auto max-w-none overflow-y-auto rounded-[24px] border-0 bg-white p-0 text-[#2A1F1A] backdrop:bg-black/20 backdrop:backdrop-blur-[12px]"
    style="width:min(calc(100% - 32px),360px);max-height:calc(100dvh - 40px);font-family:Manrope,system-ui,sans-serif">
    <div class="p-5">
        <h2 id="{{ $ref }}-title" class="text-[24px] font-semibold leading-[1.2] tracking-[-0.035em] text-[#2A1F1A]">{{ $title }}</h2>
        <p id="{{ $ref }}-message" class="mt-3 text-[15px] leading-6 text-[#777777]">{{ $message }}@if(filled($adminLinkLabel)) @if(filled($adminUrl))<a href="{{ $adminUrl }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-[#183C61] underline">{{ $adminLinkLabel }}</a>@else{{ $adminLinkLabel }}@endif.@endif</p>
        @if(filled($confirmAction) && filled($adminUrl) && blank($adminLinkLabel))
            <p class="mt-2 text-[14px] leading-5 text-[#777777]">Если нужна помощь, <a href="{{ $adminUrl }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-[#183C61] underline">напишите администратору</a>.</p>
        @endif
        <div @class(['mt-5 grid gap-2', 'grid-cols-2' => filled($adminUrl) || filled($confirmAction)])>
            <button type="button" autofocus x-on:click="$el.closest('dialog').close()"
                class="tris-mobile-press min-h-12 rounded-full bg-[#EAEAEA] px-3 text-[14px] font-semibold text-[#2A1F1A]">{{ filled($confirmAction) ? 'Отмена' : 'Закрыть' }}</button>
            @if(filled($confirmAction))
                <button type="button" wire:click="{{ $confirmAction }}" wire:loading.attr="disabled"
                    class="tris-action-primary min-h-12 rounded-full bg-[#B9DCFB] px-3 text-[14px] font-semibold text-[#183C61]">{{ $confirmLabel }}</button>
            @elseif(filled($adminUrl))
                <a href="{{ $adminUrl }}" target="_blank" rel="noopener noreferrer"
                    class="tris-action-primary flex min-h-12 min-w-0 items-center justify-center rounded-full px-3 text-center text-[14px] font-semibold text-[#183C61]"
                    style="background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%)">Написать админу</a>
            @endif
        </div>
    </div>
</dialog>
