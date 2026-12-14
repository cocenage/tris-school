@props(['summary', 'employeeId', 'staff' => true])
@php
    $manager = $summary['manager'] ?? false;
    $checkUrl = function (string $type) use ($manager, $employeeId, $summary): string {
        $filters = ['type' => $type, 'completed' => '1'];
        // A cleaner's own history is scoped by the server, not a caller-supplied ID.
        if (auth()->user()?->canViewAllStaffActivity()) {
            $filters[$type === 'anti' ? 'fillerId' : ($manager ? 'checkerId' : 'employeeId')] = (string) $employeeId;
        }

        if (!empty($summary['date_from']) && !empty($summary['date_to'])) {
            $filters['dateFrom'] = $summary['date_from'];
            $filters['dateTo'] = $summary['date_to'];
        }
        $filters['fromProfile'] = (string) $employeeId;

        return route('page-checks', $filters);
    };
    $number = fn ($value) => $value === null ? '—' : str_pad((string) $value, 2, '0', STR_PAD_LEFT);
    $activity = $summary['activity'] ?? array_fill(0, 10, 0);
    $peak = max(1, ...$activity);
@endphp
@if($staff)
    <div class="mb-3 flex items-baseline justify-between gap-2">
        <h2 class="text-[20px] font-semibold tracking-[-0.025em]">Качество работы</h2>
        <span class="shrink-0 text-[12px] text-[#777777]">За {{ $summary['month_label'] ?? \Carbon\CarbonImmutable::now('Europe/Rome')->locale('ru')->translatedFormat('F') }}</span>
    </div>
    <div class="grid grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] grid-rows-2 gap-3">
        <a href="{{ $checkUrl('control') }}" class="tris-mobile-card-press row-span-2 flex min-w-0 flex-col justify-between gap-4 rounded-[24px] bg-white p-4">
            <div class="flex items-center justify-between"><x-controls.history-icon type="control" /><x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" /></div>
            <div class="mt-1 text-[46px] font-semibold leading-none tracking-[-0.06em] tabular-nums">{{ $number($summary['control_count']) }}</div>
            @if($manager)
                <div>
                    <div class="flex h-11 items-end gap-[3px]" aria-label="Количество проведённых контролей по трёхдневным периодам">
                        @foreach($activity as $count)
                            <span title="{{ $count }}" @class(['min-w-0 flex-1 rounded-[3px]', 'bg-[#2A1F1A]' => $count > 0, 'bg-[#E8E8E8]' => $count === 0]) style="height:{{ $count > 0 ? max(10, round(100 * $count / $peak)) : 10 }}%"></span>
                        @endforeach
                    </div>
                    <div class="mt-1.5 flex justify-between gap-1 text-[10px] leading-4 text-[#999999]"><span>Начало месяца</span><span>Сегодня</span></div>
                </div>
            @else
                <div class="flex gap-1" aria-label="Последние результаты контролей">
                    @forelse($summary['controls'] as $control)
                        @php
                            $zone = $control->result_zone === 'red' && auth()->user()?->role === 'cleaner' ? 'yellow' : $control->result_zone;
                        @endphp
                        <span @class(['h-[6px] min-w-0 flex-1 rounded-full', 'bg-[#87B99A]' => $zone === 'green', 'bg-[#E4C36C]' => $zone === 'yellow', 'bg-[#DA8B84]' => $zone === 'red', 'bg-[#DCDCDC]' => !in_array($zone, ['green','yellow','red'], true)])></span>
                    @empty
                        <span class="h-[6px] flex-1 rounded-full bg-[#E9E9E9]"></span>
                    @endforelse
                </div>
            @endif
            <span class="text-[14px] font-medium leading-5">{{ $manager ? 'Проведено контролей' : 'Контроли' }}</span>
        </a>
        <a href="{{ $checkUrl('coaching') }}" class="tris-mobile-card-press flex min-h-[146px] min-w-0 flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
            <div class="flex items-center justify-between gap-2"><x-controls.history-icon type="coaching" /><x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" /></div>
                <div class="text-[36px] font-semibold leading-none tracking-[-0.05em] tabular-nums">{{ $number($summary['coaching_count']) }}</div>
            <span class="text-[14px] font-medium">{{ $manager ? 'Проведено коучингов' : 'Коучинги' }}</span>
        </a>
        @if($manager)
            <a href="{{ $checkUrl('control') }}" class="tris-mobile-card-press flex min-h-[146px] min-w-0 flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-2"><x-mobile.profile-data-icon name="team" /><x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" /></div>
                <div class="text-[36px] font-semibold leading-none tracking-[-0.05em] tabular-nums">{{ $number($summary['checked_employees'] ?? null) }}</div>
                <span class="text-[14px] font-medium">Проверено сотрудников</span>
            </a>
        @else
            <a href="{{ $checkUrl('anti') }}" class="tris-mobile-card-press flex min-h-[146px] min-w-0 flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-2"><x-controls.history-icon type="anti" /><x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]" /></div>
                <div class="text-[36px] font-semibold leading-none tracking-[-0.05em] tabular-nums">{{ $number($summary['antigoccia_count']) }}</div>
                <span class="text-[14px] font-medium">Антикапля</span>
            </a>
        @endif
    </div>
@else
    <x-mobile.empty-state title="Качество работы" description="Личная статистика проверок доступна сотрудникам с рабочими проверками." />
@endif
