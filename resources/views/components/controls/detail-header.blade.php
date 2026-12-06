@props(['type', 'title', 'date' => null, 'employee' => null, 'employeeName' => null, 'apartment' => null, 'author' => null, 'result' => null, 'resultColor' => 'text-[#777777]'])

@php
    $manager = auth()->user()?->canViewAllStaffActivity() ?? false;
    $employeeName = $employeeName ?: 'Сотрудник не указан';
@endphp

<div class="space-y-4">
    <div class="space-y-1">
        <x-mobile.page-header :title="$title" />
        <p class="text-[14px] leading-5 text-[#777777]">{{ $date ?: 'Дата не указана' }}</p>
    </div>

    <section class="space-y-1 rounded-[24px] bg-white px-4 py-4">
        <h2 class="break-words text-[20px] font-semibold leading-6 tracking-[-0.025em] text-[#2A1F1A]">
            @if($manager || ! $apartment)
                <x-controls.detail-person :person="$employee" :fallback="$employeeName" />
            @else
                {{ $apartment }}
            @endif
        </h2>
        <p class="break-words text-[14px] leading-5 text-[#777777]">
            @if($manager)
                @if($apartment){{ $apartment }}@if($type !== 'anti') · @endif @endif
            @elseif($apartment)
                <x-controls.detail-person :person="$employee" :fallback="$employeeName" />@if($type !== 'anti') · @endif
            @endif
            @if($type !== 'anti')
                <x-controls.detail-person :person="$author" fallback="Супервайзер не указан" label="Досье супервайзера" />
            @endif
        </p>
    </section>
</div>
