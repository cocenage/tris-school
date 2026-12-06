@props(['title', 'count' => null])

<section {{ $attributes->class(['space-y-3']) }}>
    <h2 class="text-[20px] font-semibold leading-6 tracking-[-0.025em] text-[#2A1F1A]">{{ $title }}@if($count !== null) <span class="text-[14px] font-normal text-[#777777]">· {{ $count }}</span>@endif</h2>
    <div class="space-y-3 rounded-[24px] bg-white p-4">
        {{ $slot }}
    </div>
</section>
