@props(['title', 'ref' => 'sheet', 'compactTypography' => false])
<dialog id="tris-sheet-{{ $ref }}" data-sheet-ref="{{ $ref }}" aria-label="{{ $title }}"
    {{ $attributes->class(['tris-mobile-bottom-sheet fixed inset-x-0 top-auto bottom-0 mx-auto mb-0 max-h-[85dvh] w-full max-w-[768px] overflow-hidden rounded-t-[28px] bg-white p-0 text-[#171717]']) }}>
    @if(\App\Services\AcademyUi::enabled(request()))
        <div class="flex h-8 touch-none cursor-grab items-center justify-center select-none" data-sheet-handle aria-hidden="true">
            <div class="h-1 w-9 rounded-full bg-[#D0D0D0]"></div>
        </div>
    @endif
    <div class="tris-sheet-panel flex max-h-[85dvh] flex-col">
        <div class="shrink-0 px-5 pb-3">
            @unless(\App\Services\AcademyUi::enabled(request()))
            <div class="flex h-8 touch-none cursor-grab items-center justify-center select-none"
                data-sheet-handle>
                <div class="h-1 w-9 rounded-full bg-[#D0D0D0]"></div>
            </div>
            @endunless
            <div class="flex items-center justify-between gap-3">
                <h2 @class(['font-semibold', 'text-[24px] leading-[1.2] tracking-[-0.035em] text-[#2A1F1A]' => $compactTypography, 'text-xl' => !$compactTypography])>{{ $title }}</h2>
                @isset($actions){{ $actions }}@endisset
                @unless(\App\Services\AcademyUi::enabled(request()))
                <button type="button" aria-label="Закрыть" data-sheet-close onclick="this.closest('dialog').close()" class="tris-mobile-press grid size-10 shrink-0 place-items-center rounded-full bg-[#F2F2F2]">
                    <x-heroicon-o-x-mark class="size-5" />
                </button>
                @endunless
            </div>
        </div>
        <div data-sheet-scroll class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-[max(16px,env(safe-area-inset-bottom))]">{{ $slot }}</div>
        @isset($footer)
            <div class="shrink-0 border-t border-[#EEEEEE] px-5 pt-3 pb-[max(16px,env(safe-area-inset-bottom))]">{{ $footer }}</div>
        @endisset
    </div>
</dialog>
