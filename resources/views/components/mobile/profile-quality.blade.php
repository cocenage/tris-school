@props(['summary', 'employeeId', 'staff' => true])
@php
    $manager = $summary['manager'] ?? false;
    $period = array_filter(['dateFrom' => $summary['date_from'] ?? '', 'dateTo' => $summary['date_to'] ?? '']);
    $checkUrl = fn ($type) => route('page-checks', ['type' => $type, 'completed' => '1'] + $period
        + (auth()->user()?->canViewAllStaffActivity()
            ? [$manager ? 'checkerId' : ($type === 'anti' ? 'fillerId' : 'employeeId') => $employeeId] : []));
    $number = fn ($value) => $value === null ? '—' : str_pad((string) $value, 2, '0', STR_PAD_LEFT);
    $activeDays = $summary['active_days'] ?? null;
@endphp
@if($staff)
    <div class="mb-3 flex items-baseline justify-between gap-2">
        <h2 class="text-[20px] font-semibold tracking-[-0.025em]">Качество работы</h2>
        <span class="shrink-0 text-[12px] text-[#777777]">30 дней</span>
    </div>
    <div class="flex flex-col gap-3">
        <a href="{{ $checkUrl('control') }}" wire:navigate class="tris-mobile-card-press flex min-h-[152px] flex-col gap-3 rounded-[24px] bg-white p-4">
            <x-controls.history-icon type="control" />
            <div class="mt-1 text-[46px] font-semibold leading-none tracking-[-0.06em] tabular-nums">{{ $number($summary['control_count']) }}</div>
            @if($manager)
                <div class="flex items-center gap-2">
                    <div class="h-[6px] min-w-0 flex-1 overflow-hidden rounded-full bg-[#E4E4E4]" role="img" aria-label="{{ $activeDays === null ? 'Нет данных об активности' : 'Дни с контролями: '.$activeDays.' из 30' }}">
                        <div class="h-full rounded-full bg-[#85B394]" style="width:{{ $activeDays === null ? 0 : min(100, max(0, 100 * $activeDays / 30)) }}%"></div>
                    </div>
                    @if($activeDays !== null)<span class="shrink-0 text-[11px] tabular-nums text-[#777777]" title="Дни с проведёнными контролями">{{ $activeDays }}/30 дней</span>@endif
                </div>
            @else
                <div class="flex gap-1" aria-label="Последние результаты контролей">
                    @forelse($summary['controls'] as $control)
                        @php($zone = $control->result_zone === 'red' && auth()->user()?->role === 'cleaner' ? 'yellow' : $control->result_zone)
                        <span @class(['h-[6px] min-w-0 flex-1 rounded-full', 'bg-[#87B99A]' => $zone === 'green', 'bg-[#E4C36C]' => $zone === 'yellow', 'bg-[#DA8B84]' => $zone === 'red', 'bg-[#DCDCDC]' => !in_array($zone, ['green','yellow','red'], true)])></span>
                    @empty
                        <span class="h-[6px] flex-1 rounded-full bg-[#E9E9E9]"></span>
                    @endforelse
                </div>
            @endif
            <span class="mt-auto text-[14px] font-medium">{{ $manager ? 'Проведено контролей' : 'Контроли' }}</span>
        </a>
        <a href="{{ $checkUrl('coaching') }}" wire:navigate class="tris-mobile-card-press flex min-h-[100px] flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
            <div class="flex items-center justify-between gap-2"><x-controls.history-icon type="coaching" /><span class="text-[36px] font-semibold leading-none tracking-[-0.05em] tabular-nums">{{ $number($summary['coaching_count']) }}</span></div>
            <span class="text-[14px] font-medium">{{ $manager ? 'Проведено коучингов' : 'Коучинги' }}</span>
        </a>
        @if($manager)
            <a href="{{ $checkUrl('control') }}" wire:navigate class="tris-mobile-card-press flex min-h-[100px] flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-2"><x-mobile.profile-data-icon name="team" /><span class="text-[36px] font-semibold leading-none tracking-[-0.05em] tabular-nums">{{ $number($summary['checked_employees'] ?? null) }}</span></div>
                <span class="text-[14px] font-medium">Проверено сотрудников</span>
            </a>
        @else
            <a href="{{ $checkUrl('anti') }}" wire:navigate class="tris-mobile-card-press flex min-h-[100px] flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-2"><x-controls.history-icon type="anti" /><span class="text-[36px] font-semibold leading-none tracking-[-0.05em] tabular-nums">{{ $number($summary['antigoccia_count']) }}</span></div>
                <span class="text-[14px] font-medium">Антикапля</span>
            </a>
        @endif
    </div>
@else
    <x-mobile.empty-state title="Качество работы" description="Личная статистика проверок доступна сотрудникам с рабочими проверками." />
@endif
