@props(['title', 'count' => null, 'compact' => false])

<section {{ $attributes->class(['space-y-3', 'rounded-[24px] bg-white p-4' => $compact]) }}>
    <h2 @class(['font-semibold leading-6 text-[#2A1F1A]', 'text-[17px]' => $compact, 'text-[20px] tracking-[-0.025em]' => !$compact])>{{ $title }}@if($count !== null) <span class="text-[14px] font-normal text-[#777777]">· {{ $count }}</span>@endif</h2>
    <div @class(['space-y-3', 'rounded-[24px] bg-white p-4' => !$compact])>
        {{ $slot }}
    </div>
</section>
