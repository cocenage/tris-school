@props(['type', 'employee' => null, 'apartment' => null, 'author' => null, 'date' => null, 'tone' => 'neutral', 'fields' => []])

@php
    $manager = auth()->user()?->canViewAllStaffActivity() ?? false;
    $employee = $employee ?: 'Сотрудник не указан';
    $apartment = $apartment ?: 'Квартира не указана';
    $title = $manager ? $employee : $apartment;
    $subtitle = $manager ? $apartment : ($type === 'anti' ? null : ($author ?: 'Супервайзер не указан'));
    $background = match ($tone) {
        'green' => 'bg-[#EAF7EF]',
        'yellow' => 'bg-[#FFF4E5]',
        'red' => 'bg-[#FDEDEC]',
        default => 'bg-white',
    };
@endphp

<section {{ $attributes->class(['rounded-[24px] p-4', $background]) }}>
    <div class="flex items-start gap-4">
        <x-controls.history-icon :type="$type" />
        <div class="min-w-0 flex-1">
            <h2 class="break-words text-[20px] font-semibold leading-6 tracking-[-0.025em]">{{ $title }}</h2>
            @if($subtitle)
                <p class="mt-1 break-words text-[14px] leading-5 text-[#777777]">{{ $subtitle }}</p>
            @endif
            <div class="mt-3 flex items-baseline justify-end gap-3 border-t border-dashed border-[#DADADA] pt-2 text-[12px] leading-4 text-[#777777]">
                @if($manager && $type !== 'anti')
                    <span class="mr-auto min-w-0 break-words">{{ $author ?: 'Супервайзер не указан' }}</span>
                @endif
                <span class="shrink-0">{{ $date ?: 'Дата не указана' }}</span>
            </div>
        </div>
    </div>
    @if($fields !== [])
        <dl class="mt-4 divide-y divide-black/5 border-t border-black/5">
            @foreach($fields as $label => $value)
                <div class="flex items-baseline justify-between gap-4 py-2.5 text-[14px] leading-5 last:pb-0">
                    <dt class="min-w-0 text-[#666666]">{{ $label }}</dt>
                    <dd class="min-w-0 max-w-[62%] break-words text-right font-medium">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    @endif
    @if($slot->isNotEmpty())
        <div class="mt-4 border-t border-black/5 pt-3">{{ $slot }}</div>
    @endif
</section>
