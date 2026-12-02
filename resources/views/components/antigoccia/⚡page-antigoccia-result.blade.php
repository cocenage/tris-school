<?php

use App\Models\AntigocciaReport;
use App\Services\Antigoccia\AntigocciaAssessment;
use App\Services\Apartments\ApartmentAccessService;
use Livewire\Component;

new class extends Component
{
    public AntigocciaReport $report;

    public function mount(AntigocciaReport $report): void
    {
        $actor = auth()->user();
        abort_unless($actor?->isApproved() && ($actor->canViewAllStaffActivity() || (int) $report->user_id === (int) $actor->id), 403);
        $this->report = $report->load(['apartment', 'user']);
    }
};
?>

@php
    $back = route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','employeeId','apartmentId','checkerId','fillerId','completed','page','fromApartment','fromProfile']), 'is_string'));
    $canViewPhotos = app(ApartmentAccessService::class)->canView(auth()->user(), $report->apartment);
@endphp

<x-slot:header>
    @if(app()->environment('mobiledev'))
        <div class="hidden"></div>
    @else
        <div class="flex h-[70px] items-center justify-between px-5">
            <a href="{{ $back }}" aria-label="Назад" class="grid size-11 place-items-center rounded-full bg-[#E9E9E9] text-[#171717]"><x-heroicon-o-arrow-left class="size-5" /></a>
            <span class="text-[18px] font-medium">Антикапля</span>
            <span class="size-11" aria-hidden="true"></span>
        </div>
    @endif
</x-slot:header>

<div x-data="controlMediaGallery" data-result-background="neutral" class="tris-check-result min-h-full bg-white px-5 pb-8 pt-[42px] text-[#171717]">
    <div class="mx-auto max-w-2xl space-y-6">
        <x-controls.detail-header type="anti" title="Антикапля" :date="$report->cleaning_date?->format('d.m.Y')"
            :employee="$report->user" :employee-name="$report->cleaner_name" :apartment="$report->apartment?->name" />

        @if($report->days_since_previous_cleaning !== null)
            <x-controls.detail-section title="Обработка">
                <div class="flex items-baseline justify-between gap-3 text-[14px] leading-5">
                    <span class="text-[#777777]">Дней после обработки</span>
                    <span class="font-medium tabular-nums">{{ $report->days_since_previous_cleaning }}</span>
                </div>
            </x-controls.detail-section>
        @endif

        <x-controls.detail-section title="Поверхности">
            <div class="space-y-5">
                @foreach(AntigocciaAssessment::SURFACES as $surface => $label)
                    @php
                        $dirt = data_get($report->answers, "$surface.dirt");
                        $dirtText = match ($dirt) { 0, '0' => 'Не видно', 1, '1' => 'Лёгкое', 2, '2' => 'Сильное', default => '—' };
                        $removal = data_get($report->answers, "$surface.removal");
                        $remaining = data_get($report->answers, "$surface.remaining");
                    @endphp
                    <div class="border-b border-black/10 pb-5 last:border-0 last:pb-0">
                        <h3 class="text-[15px] font-semibold leading-5">{{ \Illuminate\Support\Str::ucfirst(\Illuminate\Support\Str::lower($label)) }}</h3>
                        <dl class="mt-2 space-y-3 text-[14px] leading-5">
                            <div class="flex items-baseline justify-between gap-3">
                                <dt class="text-[#777777]">Степень загрязнения</dt><dd class="text-right font-medium">{{ $dirtText }}</dd>
                            </div>
                            <div>
                                <dt class="text-[#777777]">Удаление влажной салфеткой</dt>
                                <dd class="mt-1 break-words font-medium">{{ AntigocciaAssessment::removalLabel($removal) }}</dd>
                            </div>
                            <div class="flex items-baseline justify-between gap-3">
                                <dt class="text-[#777777]">Остались загрязнения</dt>
                                <dd class="font-medium {{ $remaining === 'yes' ? 'text-[#B76A16]' : ($remaining === 'no' ? 'text-[#1F7A45]' : '') }}">{{ match($remaining) { 'yes' => 'Да', 'no' => 'Нет', default => '—' } }}</dd>
                            </div>
                        </dl>
                        @if($canViewPhotos && filled(data_get($report->photos, $surface)))
                            @php($photoUrl = route('antigoccia.photo', [$report, $surface]))
                            <div class="mt-4" data-media-group="{{ $surface }}" data-media-title="{{ $label }}">
                                <button type="button" data-control-media data-kind="image" data-url="{{ $photoUrl }}" data-caption="{{ $label }}" x-on:click="open($el)" aria-label="Открыть фото: {{ $label }}" class="tris-mobile-press block w-full overflow-hidden rounded-[14px] bg-[#F5F5F5]">
                                    <img loading="lazy" decoding="async" class="max-h-60 w-full object-contain" src="{{ $photoUrl }}" alt="{{ $label }}" />
                                </button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-controls.detail-section>
        @if($canViewPhotos)
            <x-mobile.media-viewer label="Фото Антикапли" :download="false" />
        @endif
    </div>
    @if(app()->environment('mobiledev'))
        <x-mobile.page-action-bar :back="$back" />
    @endif
</div>
