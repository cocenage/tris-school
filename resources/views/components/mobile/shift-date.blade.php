@props(['date', 'focusAligned' => false])
@php($shiftDate = \Carbon\CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru'))
<header data-shift-date="{{ $date }}" class="tris-shift-date flex items-center justify-between gap-3" style="margin-bottom:{{ $focusAligned ? 'clamp(30px,8vw,42px)' : 'clamp(24px,6vw,32px)' }}" aria-label="{{ $shiftDate->translatedFormat('j F Y, l') }}">
    <time datetime="{{ $date }}" class="tris-shift-date-number inline-flex text-[72px] font-bold leading-[0.96] tracking-[-0.055em] tabular-nums text-[#111111]" style="font-variant-numeric:lining-nums tabular-nums;font-synthesis:none">
        @foreach(str_split($shiftDate->format('d')) as $digit)
            <span data-shift-date-part="digit" class="relative inline-grid h-[1.04em] w-[0.6em] place-items-center overflow-hidden leading-[1.02]"><span>{{ $digit }}</span></span>
        @endforeach
    </time>
    <div class="tris-shift-date-meta flex flex-col items-end text-right capitalize text-[clamp(18px,4.8vw,24px)] font-medium leading-[1.35] tracking-[-0.035em]" @if($focusAligned) style="font-size:21px;font-weight:600;line-height:1.2;color:#B5B5B5" @endif>
        <span data-shift-date-part="month" @class(['relative block overflow-hidden', 'text-[#858585]' => $focusAligned, 'text-[#444444]' => !$focusAligned])><span>{{ $shiftDate->translatedFormat('F') }}</span></span>
        <span data-shift-date-part="weekday" @class(['relative block overflow-hidden', 'text-[#B5B5B5]' => $focusAligned, 'text-[#858585]' => !$focusAligned])><span>{{ $shiftDate->translatedFormat('l') }}</span></span>
    </div>
</header>
