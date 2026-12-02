@props(['member'])

<article {{ $attributes->class(['flex flex-col gap-6']) }}>
    <x-mobile.profile-identity :public-member="$member" />

    @if($member['specialization'] !== '' || $member['since'] || $member['bio'] !== '')
        <section class="flex flex-col gap-2.5">
            <h3 class="px-1 text-[13px] font-medium text-[#777777]">О сотруднике</h3>
            <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4">
                @foreach(['Специализация' => $member['specialization'], 'В компании с' => $member['since']] as $label => $value)
                    @if(filled($value))
                        <div class="py-3">
                            <div class="text-[12px] text-[#777777]">{{ $label }}</div>
                            <div class="mt-1 break-words text-[15px] font-medium [overflow-wrap:anywhere]">{{ $value }}</div>
                        </div>
                    @endif
                @endforeach
                @if($member['bio'] !== '')
                    <div class="whitespace-pre-wrap break-words py-4 text-[15px] leading-6 [overflow-wrap:anywhere]">{{ $member['bio'] }}</div>
                @endif
            </div>
        </section>
    @endif

    @if($member['duties'])
        <section class="flex flex-col gap-2.5">
            <h3 class="px-1 text-[13px] font-medium text-[#777777]">Направления работы</h3>
            <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4 py-1">
                @foreach($member['duties'] as $duty)
                    @php
                        $text = mb_strtolower($duty);
                        $kind = match (true) {
                            str_contains($text, 'контрол') => 'control',
                            str_contains($text, 'коуч') => 'coaching',
                            default => null,
                        };
                        $icon = match (true) {
                            str_contains($text, 'набор'), str_contains($text, 'подбор'), str_contains($text, 'адаптац') => 'team',
                            str_contains($text, 'обуч') => 'academic-cap',
                            default => 'identification',
                        };
                    @endphp
                    <div class="flex min-h-[60px] items-center gap-3 py-4 text-[15px]">
                        @if($kind)
                            <x-controls.history-icon :type="$kind" />
                        @else
                            <x-mobile.profile-data-icon :name="$icon" />
                        @endif
                        <span class="min-w-0 flex-1 break-words [overflow-wrap:anywhere]">{{ $duty }}</span>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if($member['phone_url'] || $member['telegram_url'])
        <section class="flex flex-col gap-2.5">
            <h3 class="px-1 text-[13px] font-medium text-[#777777]">Контакты</h3>
            <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-4 py-1">
                @if($member['phone_url'])
                    <a href="{{ $member['phone_url'] }}" class="tris-mobile-press flex min-h-[60px] items-center gap-3 py-4 text-[15px]">
                        <x-heroicon-o-phone class="size-6 shrink-0" />
                        <span class="min-w-0 flex-1"><span class="block">Позвонить</span><span class="mt-1 block break-words text-[12px] text-[#777777]">{{ $member['phone'] }}</span></span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
                    </a>
                @endif
                @if($member['telegram_url'])
                    <a href="{{ $member['telegram_url'] }}" target="_blank" rel="noopener noreferrer" class="tris-mobile-press flex min-h-[60px] items-center gap-3 py-4 text-[15px]">
                        <x-heroicon-o-paper-airplane class="size-6 shrink-0" />
                        <span class="min-w-0 flex-1"><span class="block">Telegram</span><span class="mt-1 block break-words text-[12px] text-[#777777]">{{ '@'.$member['telegram'] }}</span></span>
                        <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
                    </a>
                @endif
            </div>
        </section>
    @endif
</article>
