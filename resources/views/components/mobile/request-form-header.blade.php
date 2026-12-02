@props(['title', 'type', 'description', 'guide' => true])
<header {{ $attributes->class(['mb-7']) }}>
    <div class="mb-3 flex items-center justify-between">
        <span class="grid size-12 shrink-0 place-items-center rounded-[18px] bg-white">
            <x-mobile.request-icon :type="$type" class="!size-7" />
        </span>
        @if($guide)
            <button type="button" x-on:click="window.dispatchEvent(new CustomEvent('open-guide'))" class="tris-mobile-press grid size-10 shrink-0 place-items-center rounded-full bg-white text-[#777777]" aria-label="Как заполнить?">
                <x-heroicon-o-question-mark-circle class="size-5" />
            </button>
        @endif
    </div>
    <x-mobile.page-header :title="$title" />
    <p class="mt-2 max-w-[36rem] text-[14px] leading-[21px] text-[#777777]">{{ $description }}</p>
</header>
