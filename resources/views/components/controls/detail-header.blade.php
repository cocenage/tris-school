@props(['type', 'title', 'date' => null, 'employee' => null, 'employeeName' => null, 'apartment' => null, 'author' => null, 'result' => null, 'resultColor' => 'text-[#777777]', 'structured' => false])

@php
    $manager = auth()->user()?->canViewAllStaffActivity() ?? false;
    $employeeName = $employeeName ?: 'Сотрудник не указан';
@endphp

<div class="space-y-4">
    <div class="space-y-1">
        <x-mobile.page-header :title="$title" />
        <p class="text-[14px] leading-5 text-[#777777]">{{ $date ?: 'Дата не указана' }}</p>
    </div>

    @if($structured)
        <section class="rounded-[24px] bg-white p-4">
            <h2 class="text-[17px] font-semibold">{{ $type === 'coaching' ? 'Данные коучинга' : 'Данные контроля' }}</h2>
            <div class="mt-3 divide-y divide-[#EEEEEE]">
                <div class="flex items-center gap-3 py-3 first:pt-0">
                    <span class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-full bg-[#F5F5F5] text-[#777]">
                        @if($employee?->avatar_url)<img src="{{ $employee->avatar_url }}" alt="" class="size-full object-cover" />@else{{ mb_substr($employee?->name ?: $employeeName, 0, 1) }}@endif
                    </span>
                    <div class="min-w-0 flex-1">
                        <span class="block text-[12px] text-[#777]">Сотрудник</span>
                        <x-controls.detail-person :person="$employee" :fallback="$employeeName" class="block text-[15px] font-medium" />
                    </div>
                </div>
                @if(filled($apartment))
                    <div class="flex items-center gap-3 py-3">
                        <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-[#F5F5F5] text-[#777]"><x-heroicon-o-home class="size-6" /></span>
                        <div class="min-w-0 flex-1"><span class="block text-[12px] text-[#777]">Квартира</span><strong class="block break-words text-[15px] font-medium">{{ $apartment }}</strong></div>
                    </div>
                @endif
                <div class="flex items-center gap-3 py-3 last:pb-0">
                    <span class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-full bg-[#F5F5F5] text-[#777]">
                        @if($author?->avatar_url)<img src="{{ $author->avatar_url }}" alt="" class="size-full object-cover" />@else{{ mb_substr($author?->name ?: 'С', 0, 1) }}@endif
                    </span>
                    <div class="min-w-0 flex-1">
                        <span class="block text-[12px] text-[#777]">Супервайзер</span>
                        <x-controls.detail-person :person="$author" fallback="Супервайзер не указан" label="Досье супервайзера" class="block text-[15px] font-medium" />
                    </div>
                </div>
            </div>
        </section>
    @else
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
    @endif
</div>
