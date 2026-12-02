@props(['type', 'title', 'date' => null, 'employee' => null, 'employeeName' => null, 'apartment' => null, 'author' => null, 'result' => null, 'resultColor' => 'text-[#777777]'])

@php
    $manager = auth()->user()?->canViewAllStaffActivity() ?? false;
    $apartment = $apartment ?: 'Квартира не указана';
    $employeeName = $employeeName ?: 'Сотрудник не указан';
@endphp

<div class="space-y-5">
    <x-mobile.page-header :title="$title" :subtitle="$date ?: 'Дата не указана'" />

    <section class="flex items-start gap-4">
        <x-controls.history-icon :type="$type" class="mt-1 size-9" />
        <div class="min-w-0 flex-1">
            <h2 class="break-words text-[22px] font-semibold leading-7 tracking-[-0.025em] text-[#2A1F1A]">
                @if($manager)
                    <x-controls.detail-person :person="$employee" :fallback="$employeeName" />
                @else
                    {{ $apartment }}
                @endif
            </h2>
            <p class="mt-1 break-words text-[14px] leading-5 text-[#777777]">
                @if($manager)
                    {{ $apartment }}
                @else
                    <x-controls.detail-person :person="$employee" :fallback="$employeeName" />
                @endif
            </p>
            @if($type !== 'anti' || $result)
                <div class="mt-2 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 border-t border-black/10 pt-2 text-[14px] leading-5">
                    @if($type !== 'anti')
                        <x-controls.detail-person :person="$author" fallback="Супервайзер не указан" label="Досье супервайзера" class="min-w-0 flex-1 text-[#777777]" />
                    @endif
                    @if($result)
                        <span class="ml-auto shrink-0 font-medium {{ $resultColor }}">{{ $result }}</span>
                    @endif
                </div>
            @endif
        </div>
    </section>
</div>
