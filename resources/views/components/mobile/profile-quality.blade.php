@props(['summary', 'history' => '', 'antigocciaHistory' => '', 'staff' => true])
@if($staff)
    <div class="mb-3 flex items-baseline justify-between">
        <h2 class="text-[18px] font-semibold tracking-tight">Качество работы</h2>
        <span class="text-[12px] text-[#777777]">30 дней</span>
    </div>
    <div class="grid grid-cols-2 gap-3">
        <div class="flex min-w-0 flex-col justify-between gap-4 rounded-[24px] bg-white p-4">
            <span class="relative grid size-8 place-items-center"><x-heroicon-s-clipboard-document-check class="size-7 text-[#B5B5B5]" /><x-heroicon-o-clipboard-document-check class="absolute inset-0 size-7 text-[#2A1F1A]" /></span>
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
        </div>
        <div class="grid gap-3">
            <div class="flex flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-1"><x-heroicon-o-magnifying-glass class="size-6 text-[#2A1F1A]" /><span class="text-[29px] font-semibold leading-none tracking-tight tabular-nums">{{ $summary['coaching_count'] === null ? '—' : str_pad((string) $summary['coaching_count'], 2, '0', STR_PAD_LEFT) }}</span></div>
                <span class="text-[14px] font-medium">Коучинги</span>
            </div>
            <div class="flex flex-col justify-between gap-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center justify-between gap-1"><svg viewBox="0 0 24 24" class="size-6" aria-hidden="true"><path d="M12 2C9 7 5 10.5 5 15a7 7 0 0 0 14 0c0-4.5-4-8-7-13Z" fill="#B5B5B5"/><path d="M12 2C9 7 5 10.5 5 15a7 7 0 0 0 14 0c0-4.5-4-8-7-13ZM8 15c0 2 1.2 3.5 3 4" fill="none" stroke="#2A1F1A" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="text-[29px] font-semibold leading-none tracking-tight tabular-nums">{{ $summary['antigoccia_count'] === null ? '—' : str_pad((string) $summary['antigoccia_count'], 2, '0', STR_PAD_LEFT) }}</span></div>
                <div><span class="text-[14px] font-medium">Антикапля</span><p class="mt-1 text-[11px] text-[#777777]">Анкет заполнено</p></div>
            </div>
        </div>
    </div>
    @if(filled($history ?? null))
        <a href="{{ $history }}" wire:navigate class="tris-mobile-card-press mt-3 flex min-h-14 items-center gap-3 rounded-[24px] bg-white p-4 text-[15px] font-medium"><span class="flex-1">История контролей и коучингов</span><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></a>
    @endif
    @if(filled($antigocciaHistory ?? null))
        <a href="{{ $antigocciaHistory }}" wire:navigate class="tris-mobile-card-press mt-3 flex min-h-14 items-center gap-3 rounded-[24px] bg-white p-4 text-[15px] font-medium"><span class="flex-1">История Антикапли</span><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></a>
    @endif
@else
    <x-mobile.empty-state title="Качество работы" description="Личная статистика проверок доступна сотрудникам с рабочими проверками." />
@endif
