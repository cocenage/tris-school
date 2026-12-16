@props(['date'])
@php($shiftDate = \Carbon\CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru'))
<header data-shift-date="{{ $date }}" class="tris-shift-date flex items-center justify-between gap-3" style="margin-bottom:clamp(24px,6vw,32px)" aria-label="{{ $shiftDate->translatedFormat('j F Y, l') }}">
    <time datetime="{{ $date }}" class="tris-shift-date-number inline-flex text-[72px] font-bold leading-[0.96] tracking-[-0.055em] tabular-nums text-[#111111]" style="font-variant-numeric:lining-nums tabular-nums;font-synthesis:none">
        @foreach(str_split($shiftDate->format('d')) as $digit)
            <span data-shift-date-part="digit" class="relative inline-grid h-[1.04em] w-[0.6em] place-items-center overflow-hidden leading-[1.02]"><span>{{ $digit }}</span></span>
        @endforeach
    </time>
    <div class="tris-shift-date-meta flex flex-col items-end text-right capitalize text-[clamp(18px,4.8vw,24px)] font-medium leading-[1.35] tracking-[-0.035em]">
        <span data-shift-date-part="month" class="relative block overflow-hidden text-[#444444]"><span>{{ $shiftDate->translatedFormat('F') }}</span></span>
        <span data-shift-date-part="weekday" class="relative block overflow-hidden text-[#858585]"><span>{{ $shiftDate->translatedFormat('l') }}</span></span>
    </div>
</header>
