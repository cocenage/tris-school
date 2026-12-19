@props(['record', 'listState' => []])
@php
    $kind = $record->history_type;
    $isAnti = $kind === 'anti';
    $manager = auth()->user()?->canViewAllStaffActivity() ?? false;
    $background = $kind === 'control' ? match ($record->result_zone) {
        'green' => 'bg-[#EAF7EF]',
        'yellow' => 'bg-[#FFF4E5]',
        'red' => $manager ? 'bg-[#FCE8E8]' : 'bg-[#FFF4E5]',
        default => 'bg-white',
    } : 'bg-white';
    $href = match ($kind) {
        'tea' => route('tea.show',$record),
        'control' => route('page-profile.checks.result', [$record, 'from' => 'checks', 'list' => $listState]),
        'coaching' => route('page-coachings.show', [$record, 'from' => 'checks', 'list' => $listState]),
        'anti' => route('antigoccia.show', [$record, 'list' => $listState]),
    };
    $author = $isAnti ? ($record->user?->name ?? $record->cleaner_name) : $record->supervisor?->name;
    $apartment = $kind === 'tea' ? 'Чаепитие · '.$record->category : ($record->apartment?->name ?? 'Квартира не указана');
    $employee = $isAnti ? $author : $record->cleaner?->name;
    $title = $manager ? ($employee ?: 'Сотрудник не указан') : $apartment;
    $subtitle = $manager ? $apartment : ($isAnti ? 'Антикапля' : ($author ?: 'Супервайзер не указан'));
@endphp
<a href="{{ $href }}" @if(\App\Services\MobilePreview::usesShell(request())) wire:navigate @endif
    @if($kind === 'control') style="background-color:{{ match($record->result_zone) { 'green' => '#EAF7EF', 'yellow' => '#FFF4E5', 'red' => $manager ? '#FCE8E8' : '#FFF4E5', default => '#F1F1F1' } }}" @endif
    {{ $attributes->class(['tris-mobile-card-press block rounded-[24px] px-4 pt-4 pb-[14px] text-[#171717]', $background]) }}>
    <div class="flex w-full items-start gap-4">
        <span class="shrink-0"><x-controls.history-icon :type="$kind" /></span>
        <div class="min-w-0 flex-1">
            <div class="flex items-start justify-between gap-2">
                <h2 class="min-w-0 break-words text-[16px] font-semibold leading-[22px]">{{ $title }}</h2>
                <x-heroicon-o-chevron-right class="mt-0.5 size-4 shrink-0 text-[#999999]" />
            </div>
            <div class="mt-1 break-words text-[14px] font-normal leading-5 text-[#777777]">{{ $subtitle }}</div>
            <div class="mt-1 flex items-baseline justify-end gap-2 border-t border-dashed border-[#DADADA] pt-[5px]">
                @if($manager && ! $isAnti)
                    <span class="mr-auto min-w-0 break-words text-[12px] font-normal leading-4 text-[#777777]">{{ $author ?: '—' }}</span>
                @endif
                <span class="shrink-0 text-[12px] font-normal leading-4 text-[#777777]">{{ $record->history_date?->format('d.m.Y') ?? 'Дата не указана' }}</span>
            </div>
        </div>
    </div>
</a>
