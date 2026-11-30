@props(['summary', 'employeeId', 'staff' => true])
@php
    $checkUrl = fn ($type) => route('page-checks', ['type' => $type] + (auth()->user()?->canViewAllStaffActivity() ? ['employeeId' => $employeeId] : []));
@endphp
@if($staff)
    <div class="mb-3 flex items-baseline justify-between">
        <h2 class="text-[18px] font-semibold tracking-tight">Качество работы</h2>
        <span class="text-[12px] text-[#777777]">30 дней</span>
    </div>
    <div class="grid grid-cols-2 gap-3">
        <a href="{{ $checkUrl('control') }}" wire:navigate class="tris-mobile-card-press flex min-w-0 flex-col justify-between gap-4 rounded-[24px] bg-white p-4">
            <x-controls.history-icon type="control" class="size-7" />
            <div class="text-[38px] font-semibold leading-none tracking-[-0.05em] tabular-nums">{{ $summary['control_count'] === null ? '—' : str_pad((string) $summary['control_count'], 2, '0', STR_PAD_LEFT) }}</div>
            <div class="flex gap-1" aria-label="Последние результаты контролей">
                @forelse($summary['controls'] as $control)
                    @php($zone = $control->result_zone === 'red' && auth()->user()?->role === 'cleaner' ? 'yellow' : $control->result_zone)
                    <span @class(['h-[7px] min-w-0 flex-1 rounded-full', 'bg-[#87B99A]' => $zone === 'green', 'bg-[#E4C36C]' => $zone === 'yellow', 'bg-[#DA8B84]' => $zone === 'red', 'bg-[#DCDCDC]' => !in_array($zone, ['green','yellow','red'], true)])></span>
                @empty
                    <span class="h-[7px] flex-1 rounded-full bg-[#E9E9E9]"></span>
                @endforelse
            </div>
            <div><div class="text-[15px] font-semibold">Контроли</div><div class="mt-1 text-[12px] text-[#777777]">{{ $summary['last_control'] ? 'Последний · '.$summary['last_control']->locale('ru')->translatedFormat('j M') : 'Нет результатов за период' }}</div></div>
        </a>
        <div class="grid gap-3">
            <a href="{{ $checkUrl('coaching') }}" wire:navigate class="tris-mobile-card-press flex flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-1"><x-controls.history-icon type="coaching" /><span class="text-[29px] font-semibold leading-none tracking-tight tabular-nums">{{ $summary['coaching_count'] === null ? '—' : str_pad((string) $summary['coaching_count'], 2, '0', STR_PAD_LEFT) }}</span></div>
                <span class="text-[14px] font-medium">Коучинги</span>
            </a>
            <a href="{{ $checkUrl('anti') }}" wire:navigate class="tris-mobile-card-press flex flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-1"><x-controls.history-icon type="anti" /><span class="text-[29px] font-semibold leading-none tracking-tight tabular-nums">{{ $summary['antigoccia_count'] === null ? '—' : str_pad((string) $summary['antigoccia_count'], 2, '0', STR_PAD_LEFT) }}</span></div>
                <div><span class="text-[14px] font-medium">Антикапля</span><p class="mt-1 text-[11px] text-[#777777]">Анкет заполнено</p></div>
            </a>
        </div>
    </div>
@else
    <x-mobile.empty-state title="Качество работы" description="Личная статистика проверок доступна сотрудникам с рабочими проверками." />
@endif
