@props(['month', 'days', 'mode' => 'weekend'])

<div {{ $attributes->class(['pt-4 pb-3']) }}>
    <div class="mb-3 flex items-center justify-between">
        <button type="button" wire:click="prevMonth" aria-label="Предыдущий месяц"
            @disabled($month->lte(now()->startOfMonth()))
            class="tris-mobile-press grid size-10 place-items-center rounded-full bg-[#F5F5F5] text-[#2A1F1A] disabled:opacity-30">
            <x-heroicon-o-chevron-left class="size-[18px]" />
        </button>
        <div class="text-[16px] font-semibold tracking-[-0.02em] text-[#2A1F1A] capitalize">{{ $month->translatedFormat('F Y') }}</div>
        <button type="button" wire:click="nextMonth" aria-label="Следующий месяц"
            class="tris-mobile-press grid size-10 place-items-center rounded-full bg-[#F5F5F5] text-[#2A1F1A]">
            <x-heroicon-o-chevron-right class="size-[18px]" />
        </button>
    </div>
    <div class="mb-2 grid grid-cols-7">
        @foreach(['Пн','Вт','Ср','Чт','Пт','Сб','Вс'] as $weekday)
            <div class="text-center text-[12px] font-medium text-[#777777]">{{ $weekday }}</div>
        @endforeach
    </div>
    <div class="grid grid-cols-7 gap-1">
        @foreach($days as $day)
            @php
                $inactive = !$day['current'];
                $past = $day['past'];
                $selected = !empty($day['selected']);
                $inside = $mode === 'vacation' && !empty($day['inside']);
                $peak = !empty($day['peak']);
                $mandatory = !empty($day['mandatory']);
                $status = match(true) {
                    $past => 'bg-[#F0F0F0] text-[#AAAAAA]',
                    $peak => 'bg-[#F8DEDE] text-[#A83C3C]',
                    !empty($day['approved']) => 'bg-[#EBE2F3] text-[#796098]',
                    $mandatory => 'bg-[#F8EDCF] text-[#94701F]',
                    !empty($day['rejected']) => 'bg-[#F8DEDE] text-[#A83C3C]',
                    $inside => 'bg-[#E4E4E4] text-[#222222]',
                    default => 'bg-[#F1F1F1] text-[#222222]',
                };
                $label = \Carbon\Carbon::parse($day['date'])->translatedFormat('j F Y');
                $label .= match(true) {
                    $past => ', прошедшая дата',
                    $peak => ', пиковая нагрузка',
                    !empty($day['approved']) => ', одобрено',
                    !empty($day['requested']) => ', на рассмотрении',
                    !empty($day['rejected']) => ', отклонено',
                    $mandatory => ', обязательный рабочий день',
                    default => '',
                };
            @endphp
            <button type="button" wire:key="{{ $mode }}-calendar-{{ $day['date'] }}"
                wire:click="selectDate('{{ $day['date'] }}')" @disabled($inactive)
                aria-label="{{ $label }}" aria-pressed="{{ $selected ? 'true' : 'false' }}"
                @class(['tris-mobile-press relative flex min-h-[39px] w-full min-w-0 items-center justify-center rounded-[8px] border text-[15px] h-[clamp(38px,10vw,44px)]', $status, 'opacity-[.42]' => !$day['current'], 'border-[#222222] font-bold' => $selected && !$past, 'border-transparent' => !$selected || $past])>
                {{ $day['day'] }}
                @if(!empty($day['requested']))
                    <span class="absolute bottom-[4px] size-1 rounded-full bg-[#2D6494]" aria-hidden="true"></span>
                @endif
            </button>
        @endforeach
    </div>
</div>
