@props(['record', 'listState' => []])
@php
    $kind = $record->history_type;
    $isAnti = $kind === 'anti';
    $background = $kind === 'control' ? match ($record->result_zone) {
        'green' => 'bg-[#1F7A45]',
        'yellow', 'red' => 'bg-[#B76A16]',
        default => 'bg-white',
    } : 'bg-white';
    $isGreen = $kind === 'control' && $record->result_zone === 'green';
    $isAmber = $kind === 'control' && in_array($record->result_zone, ['yellow', 'red'], true);
    $foreground = $isGreen ? 'text-white' : ($isAmber ? 'text-[#111111]' : 'text-[#171717]');
    $secondary = ($isGreen || $isAmber) ? $foreground : 'text-[#777777]';
    $chevron = ($isGreen || $isAmber) ? $foreground : 'text-[#999999]';
    $separator = $isGreen ? 'border-white/40' : ($isAmber ? 'border-black/30' : 'border-[#DADADA]');
    $href = match ($kind) {
        'control' => route('page-profile.checks.result', [$record, 'from' => 'checks', 'list' => $listState]),
        'coaching' => route('page-coachings.show', [$record, 'from' => 'checks', 'list' => $listState]),
        'anti' => route('antigoccia.show', [$record, 'list' => $listState]),
    };
    $author = $isAnti ? ($record->user?->name ?? $record->cleaner_name) : $record->supervisor?->name;
    $manager = auth()->user()?->canViewAllStaffActivity() ?? false;
    $apartment = $record->apartment?->name ?? 'Квартира не указана';
    $employee = $isAnti ? $author : $record->cleaner?->name;
    $title = $manager ? ($employee ?: 'Сотрудник не указан') : $apartment;
    $subtitle = $manager ? $apartment : ($isAnti ? 'Антикапля' : ($author ?: 'Супервайзер не указан'));
@endphp
<a href="{{ $href }}" @if(app()->environment('mobiledev')) wire:navigate @endif
    {{ $attributes->class(['tris-mobile-card-press block rounded-[24px] px-4 pt-4 pb-[14px]', $background, $foreground]) }}>
    <div class="flex w-full items-start gap-4">
        <span @class(['shrink-0', 'invert' => $isGreen])><x-controls.history-icon :type="$kind" /></span>
        <div class="min-w-0 flex-1">
            <div class="flex items-start justify-between gap-2">
                <h2 class="min-w-0 break-words text-[16px] font-semibold leading-[22px]">{{ $title }}</h2>
                <x-heroicon-o-chevron-right class="mt-0.5 size-4 shrink-0 {{ $chevron }}" />
            </div>
            <div class="mt-1 break-words text-[14px] font-normal leading-5 {{ $secondary }}">{{ $subtitle }}</div>
            <div class="mt-1 flex items-baseline justify-end gap-2 border-t border-dashed {{ $separator }} pt-[5px]">
                @if($manager && ! $isAnti)
                    <span class="mr-auto min-w-0 break-words text-[12px] font-normal leading-4 {{ $secondary }}">{{ $author ?: '—' }}</span>
                @endif
                <span class="shrink-0 text-[12px] font-normal leading-4 {{ $secondary }}">{{ $record->history_date?->format('d.m.Y') ?? 'Дата не указана' }}</span>
            </div>
        </div>
    </div>
</a>
