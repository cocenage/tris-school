@props(['summary', 'own' => false])
@if($own && $summary['learning'] !== null)
    @php($progress = $summary['learning'])
    <a href="{{ route('page-home.instructions') }}" wire:navigate class="tris-mobile-card-press block rounded-[24px] bg-white p-4">
        <div class="flex items-center justify-between gap-3"><x-heroicon-o-academic-cap class="size-7 text-[#2A1F1A]" /><x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></div>
        <div class="mt-4 flex items-baseline justify-between gap-2"><span class="text-[36px] font-semibold leading-none tracking-tight tabular-nums">{{ $progress['percent'] }}%</span><span class="text-[13px] text-[#777777]">{{ $progress['completed'] }} из {{ $progress['total'] }}</span></div>
        <div class="mt-3 h-[7px] overflow-hidden rounded-full bg-[#E9E9E9]"><div class="h-full rounded-full bg-[#85B394]" style="width:{{ $progress['percent'] }}%"></div></div>
        <p class="mt-3 text-[15px] font-semibold">База знаний</p><p class="mt-1 text-[12px] text-[#777777]">Пройденные инструкции</p>
    </a>
@else
    <x-mobile.empty-state title="Развитие" description="{{ $own ? 'Прогресс обучения пока недоступен.' : 'Данные профессионального развития пока не доступны в профиле сотрудника.' }}" />
@endif
