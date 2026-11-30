@props(['summary', 'employeeId', 'staff' => true])
@php
    $manager = $summary['manager'] ?? false;
    $period = array_filter(['dateFrom' => $summary['date_from'] ?? '', 'dateTo' => $summary['date_to'] ?? '']);
    $checkUrl = fn ($type) => route('page-checks', ['type' => $type, 'completed' => '1'] + $period
        + (auth()->user()?->canViewAllStaffActivity()
            ? [$manager ? 'checkerId' : ($type === 'anti' ? 'fillerId' : 'employeeId') => $employeeId] : []));
    $number = fn ($value) => $value === null ? '—' : str_pad((string) $value, 2, '0', STR_PAD_LEFT);
    $activity = $summary['activity'] ?? array_fill(0, 10, 0);
    $peak = max(1, ...$activity);
@endphp
@if($staff)
    <div class="mb-3 flex items-baseline justify-between gap-2">
        <h2 class="text-[18px] font-semibold tracking-[-0.025em]">Качество работы</h2>
        <span class="shrink-0 text-[12px] text-[#777777]">30 дней</span>
    </div>
    <div class="grid grid-cols-2 items-stretch gap-3">
        <a href="{{ $checkUrl('control') }}" wire:navigate class="tris-mobile-card-press flex min-w-0 flex-col justify-between gap-4 rounded-[24px] bg-white p-4">
            <div class="flex items-center justify-between gap-2">
                <x-controls.history-icon type="control" class="size-7" />
                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" />
            </div>
            <div class="text-[44px] font-semibold leading-none tracking-[-0.065em] tabular-nums">{{ $number($summary['control_count']) }}</div>
            @if($manager)
                <div>
                    <div class="flex h-10 items-end gap-1" aria-label="Количество контролей по трёхдневным периодам">
                        @foreach($activity as $count)
                            <span title="{{ $count }}" @class(['min-w-0 flex-1 rounded-[3px]', 'bg-[#2A1F1A]' => $count > 0, 'bg-[#E8E8E8]' => $count === 0]) style="height:{{ $count > 0 ? max(12, round(100 * $count / $peak)) : 10 }}%"></span>
                        @endforeach
                    </div>
                    <div class="mt-1.5 flex justify-between text-[10px] text-[#999999]"><span>30 дней назад</span><span>Сегодня</span></div>
                </div>
            @else
                <div class="flex gap-1" aria-label="Последние результаты контролей">
                    @forelse($summary['controls'] as $control)
                        @php($zone = $control->result_zone === 'red' && auth()->user()?->role === 'cleaner' ? 'yellow' : $control->result_zone)
                        <span @class(['h-[7px] min-w-0 flex-1 rounded-full', 'bg-[#87B99A]' => $zone === 'green', 'bg-[#E4C36C]' => $zone === 'yellow', 'bg-[#DA8B84]' => $zone === 'red', 'bg-[#DCDCDC]' => !in_array($zone, ['green','yellow','red'], true)])></span>
                    @empty
                        <span class="h-[7px] flex-1 rounded-full bg-[#E9E9E9]"></span>
                    @endforelse
                </div>
            @endif
            <div><div class="text-[15px] font-semibold">Контроли</div><div class="mt-1 text-[12px] leading-4 text-[#777777]">{{ $manager ? 'Проведено проверок' : ($summary['last_control'] ? 'Последний · '.$summary['last_control']->locale('ru')->translatedFormat('j M') : 'Нет результатов за период') }}</div></div>
        </a>
        <div class="grid auto-rows-fr gap-3">
            <a href="{{ $checkUrl('coaching') }}" wire:navigate class="tris-mobile-card-press flex min-w-0 flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-2"><x-controls.history-icon type="coaching" /><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></div>
                <div><div class="text-[32px] font-semibold leading-none tracking-[-0.045em] tabular-nums">{{ $number($summary['coaching_count']) }}</div><div class="mt-2 text-[14px] font-medium">Коучинги</div>@if($manager)<p class="mt-1 text-[11px] text-[#777777]">Проведено</p>@endif</div>
            </a>
            @if($manager)
                <a href="{{ $checkUrl('control') }}" wire:navigate class="tris-mobile-card-press flex min-w-0 flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                    <div class="flex items-center justify-between gap-2"><x-mobile.profile-data-icon name="team" /><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></div>
                    <div><div class="text-[32px] font-semibold leading-none tracking-[-0.045em] tabular-nums">{{ $number($summary['checked_employees'] ?? null) }}</div><div class="mt-2 break-words text-[14px] font-medium">Сотрудники</div><p class="mt-1 text-[11px] leading-4 text-[#777777]">Уникальных проверено</p></div>
                </a>
            @else
                <a href="{{ $checkUrl('anti') }}" wire:navigate class="tris-mobile-card-press flex min-w-0 flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                    <div class="flex items-center justify-between gap-2"><x-controls.history-icon type="anti" /><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></div>
                    <div><div class="text-[32px] font-semibold leading-none tracking-[-0.045em] tabular-nums">{{ $number($summary['antigoccia_count']) }}</div><div class="mt-2 text-[14px] font-medium">Антикапля</div><p class="mt-1 text-[11px] text-[#777777]">Анкет заполнено</p></div>
                </a>
            @endif
        </div>
    </div>
@else
    <x-mobile.empty-state title="Качество работы" description="Личная статистика проверок доступна сотрудникам с рабочими проверками." />
@endif
