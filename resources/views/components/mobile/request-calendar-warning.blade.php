@props(['title', 'ref', 'model', 'message', 'adminUrl' => null])

<dialog wire:key="calendar-warning-{{ $ref }}" wire:ignore.self
    x-data="{ modalOpen: @entangle($model).live }"
    x-effect="if (modalOpen && !$el.open) $el.showModal(); else if (!modalOpen && $el.open) $el.close()"
    x-on:close.self="modalOpen = false"
    x-on:cancel.prevent="$el.close()"
    x-on:click.self="$el.close()"
    aria-labelledby="{{ $ref }}-title" aria-describedby="{{ $ref }}-message"
    class="fixed inset-0 m-auto max-w-none overflow-y-auto rounded-[24px] border-0 bg-white p-0 text-[#2A1F1A] backdrop:bg-black/20 backdrop:backdrop-blur-[12px]"
    style="width:min(calc(100% - 40px),340px);max-height:calc(100dvh - 40px)">
    <div class="p-5">
        <div class="flex items-start justify-between gap-3">
            <h2 id="{{ $ref }}-title" class="min-w-0 pt-1 text-[20px] font-semibold leading-[1.25] tracking-[-0.035em]">{{ $title }}</h2>
            <button type="button" aria-label="Закрыть" x-on:click="$el.closest('dialog').close()"
                class="tris-mobile-press -mr-1 -mt-1 grid size-9 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777777]">
                <x-heroicon-o-x-mark class="size-5" />
            </button>
        </div>
        <p id="{{ $ref }}-message" class="mt-2 text-[14px] leading-5 text-[#777777]">{{ $message }}</p>
        <div class="mt-5">
            @if(filled($adminUrl))
                <a href="{{ $adminUrl }}" target="_blank" rel="noopener noreferrer"
                    class="tris-action-primary flex min-h-11 w-full items-center justify-center rounded-full px-4 text-center text-[14px] font-semibold text-[#183C61]"
                    style="background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%)">Написать администратору</a>
            @else
                <button type="button" x-on:click="$el.closest('dialog').close()"
                    class="tris-action-primary min-h-11 w-full rounded-full px-4 text-[14px] font-semibold text-[#183C61]"
                    style="background:radial-gradient(ellipse at 50% -22%,#78b3f5 0%,#b9dcfb 58%,#e6f4ff 100%)">Понятно</button>
            @endif
        </div>
    </div>
</dialog>
