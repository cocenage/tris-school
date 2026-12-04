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
    <div class="grid grid-cols-7 gap-y-1">
        @foreach($days as $day)
            @php
                $inactive = !$day['current'] || $day['past'];
                $selected = !empty($day['selected']);
                $inside = $mode === 'vacation' && !empty($day['inside']);
                $peak = !empty($day['peak']);
                $mandatory = !empty($day['mandatory']);
                $status = match(true) {
                    $inactive => 'text-[#B7B7B7]',
                    $peak => 'bg-[#FDE2E2] text-[#B42318]',
                    !empty($day['approved']) => 'bg-[#ECFDF3] text-[#027A48]',
                    !empty($day['requested']) => 'bg-[#F6EFE4] text-[#8A5A2B]',
                    !empty($day['rejected']) => 'bg-[#FDECEC] text-[#C74A4A]',
                    $mandatory => 'bg-[#FFF0DE] text-[#B76A16]',
                    $inside => 'bg-[#EAEAEA] text-[#2A1F1A]',
                    $selected => 'bg-[#2A1F1A] text-white font-semibold',
                    default => 'text-[#2A1F1A] hover:bg-[#F5F5F5]',
                };
                $label = \Carbon\Carbon::parse($day['date'])->translatedFormat('j F Y');
                $label .= match(true) {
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
                @class(['tris-mobile-press relative mx-auto flex aspect-square w-full max-w-[42px] items-center justify-center rounded-full text-[15px]', $status, 'opacity-30' => !$day['current']])>
                {{ $day['day'] }}
            </button>
        @endforeach
    </div>
</div>
