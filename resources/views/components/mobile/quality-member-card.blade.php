@props(['member'])

@php
    $initials = collect(preg_split('/\s+/u', $member['name'], -1, PREG_SPLIT_NO_EMPTY) ?: [])
        ->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    $icons = [
        'подбор' => 'users', 'набор' => 'users', 'обуч' => 'book-open',
        'контрол' => 'magnifying-glass', 'коуч' => 'academic-cap',
        'адаптац' => 'user-plus', 'график' => 'calendar-days',
    ];
@endphp

<article {{ $attributes->class(['overflow-hidden rounded-[24px] bg-white p-4 text-[#171717]']) }}>
    <div class="flex items-center gap-4">
        <div class="relative grid size-[84px] shrink-0 place-items-center overflow-hidden rounded-[24px] bg-[#F0EDEB] text-[26px] font-semibold tracking-[-0.035em] text-[#81736A]">
            {{ $initials }}
            @if($member['avatar'])
                <img src="{{ $member['avatar'] }}" alt="" loading="lazy" decoding="async" class="absolute inset-0 size-full object-cover" onerror="this.hidden=true">
            @endif
        </div>
        <div class="min-w-0 flex-1">
            <p class="text-[12px] font-medium text-[#777777]">Супервайзер</p>
            <h2 class="mt-1 break-words text-[24px] font-semibold leading-tight tracking-[-0.035em] [overflow-wrap:anywhere]">{{ $member['name'] }}</h2>
            @if($member['specialization'] !== '')
                <p class="mt-1 break-words text-[14px] font-medium leading-5 text-[#555555]">{{ $member['specialization'] }}</p>
            @endif
        </div>
    </div>
    @if($member['since'])
        <div class="mt-4 flex items-center gap-2 text-[13px] leading-5 text-[#777777]">
            <x-heroicon-o-calendar-days class="size-[18px] shrink-0" />
            <span>В компании с {{ $member['since'] }}</span>
        </div>
    @endif
    @if($member['duties'])
        <div class="mt-4 border-t border-[#EEEEEE] pt-4">
            <h3 class="mb-3 text-[12px] font-medium text-[#777777]">Направления работы</h3>
            <div class="grid grid-cols-2 gap-2">
                @foreach($member['duties'] as $duty)
                    @php
                        $icon = 'check-circle';
                        foreach ($icons as $needle => $candidate) {
                            if (str_contains(mb_strtolower($duty), $needle)) {
                                $icon = $candidate;
                                break;
                            }
                        }
                    @endphp
                    <div class="flex min-w-0 items-center gap-2 rounded-[16px] bg-[#F5F5F5] px-3 py-3">
                        <x-dynamic-component :component="'heroicon-o-'.$icon" class="size-5 shrink-0 text-[#5C514B]" />
                        <span class="min-w-0 break-words text-[13px] font-medium leading-[18px] [overflow-wrap:anywhere]">{{ $duty }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
    @if($member['bio'] !== '')
        <p class="mt-4 whitespace-pre-wrap break-words text-[14px] leading-6 text-[#555555] [overflow-wrap:anywhere]">{{ $member['bio'] }}</p>
    @endif
    @if($member['phone_url'] || $member['telegram_url'])
        <div class="mt-4 flex flex-wrap gap-2 border-t border-[#EEEEEE] pt-4">
            @if($member['phone_url'])
                <a href="{{ $member['phone_url'] }}" class="tris-mobile-press flex min-h-11 min-w-0 flex-1 items-center justify-center gap-2 rounded-full bg-[#2A1F1A] px-3 py-3 text-[14px] font-medium text-white" aria-label="Позвонить: {{ $member['phone'] }}">
                    <x-heroicon-o-phone class="size-[18px] shrink-0" /> <span class="min-w-0 text-center"><span class="block">Позвонить</span><span class="mt-0.5 block break-all text-[11px] font-normal text-white/80">{{ $member['phone'] }}</span></span>
                </a>
            @endif
            @if($member['telegram_url'])
                <a href="{{ $member['telegram_url'] }}" target="_blank" rel="noopener noreferrer" class="tris-mobile-press flex min-h-11 min-w-0 flex-1 items-center justify-center gap-2 rounded-full bg-[#F0EDEB] px-3 py-3 text-[14px] font-medium text-[#2A1F1A]">
                    <x-heroicon-o-paper-airplane class="size-[18px] shrink-0" /> <span class="min-w-0 text-center"><span class="block">Telegram</span><span class="mt-0.5 block break-all text-[11px] font-normal text-[#777777]">{{ '@'.$member['telegram'] }}</span></span>
                </a>
            @endif
        </div>
    @endif
</article>
