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

<div x-data="controlMediaGallery" data-result-background="neutral" class="tris-check-result min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif] sm:px-6">
    <div class="mx-auto max-w-2xl space-y-4">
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

        <section class="space-y-4" aria-label="Поверхности">
            <h2 class="text-[20px] font-semibold leading-6 tracking-[-0.025em]">Поверхности</h2>
            <div class="space-y-4">
                @foreach(AntigocciaAssessment::SURFACES as $surface => $label)
                    @php
                        $dirt = data_get($report->answers, "$surface.dirt");
                        $dirtText = match ($dirt) { 0, '0' => 'Не видно', 1, '1' => 'Лёгкое', 2, '2' => 'Сильное', default => '—' };
                        $removal = data_get($report->answers, "$surface.removal");
                        $remaining = data_get($report->answers, "$surface.remaining");
                    @endphp
                    <div class="space-y-3">
                        <h3 class="text-[20px] font-semibold leading-6 tracking-[-0.02em]">{{ \Illuminate\Support\Str::ucfirst(\Illuminate\Support\Str::lower($label)) }}</h3>
                        <div class="rounded-[24px] bg-white px-3.5 py-1">
                        <dl class="divide-y divide-[#EEEEEE]">
                            <div class="space-y-2 py-3">
                                <dt class="px-1 text-[16px] font-semibold leading-[1.4]">Степень загрязнения</dt>
                                <dd class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-[15px] font-medium {{ match($dirt) { 0, '0' => 'bg-[#DDEFE2]', 1, '1', 2, '2' => 'bg-[#F5E7CA]', default => 'bg-[#F5F5F5]' } }}"><span class="min-w-0 flex-1 break-words">{{ $dirtText }}</span>@if($dirtText !== '—')<x-heroicon-o-check class="size-5 shrink-0" />@endif</dd>
                            </div>
                            <div class="space-y-2 py-3">
                                <dt class="px-1 text-[16px] font-semibold leading-[1.4]">Удаление влажной салфеткой</dt>
                                <dd class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-[15px] font-medium {{ match($removal) { 'easy' => 'bg-[#DDEFE2]', 'medium', 'hard' => 'bg-[#F5E7CA]', default => 'bg-[#E4E4E4]' } }}"><span class="min-w-0 flex-1 break-words">{{ AntigocciaAssessment::removalLabel($removal) }}</span>@if(isset(AntigocciaAssessment::REMOVAL_OPTIONS[$removal]))<x-heroicon-o-check class="size-5 shrink-0" />@endif</dd>
                            </div>
                            <div class="space-y-2 py-3">
                                <dt class="px-1 text-[16px] font-semibold leading-[1.4]">Остались загрязнения</dt>
                                <dd class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-[15px] font-medium {{ match($remaining) { 'yes' => 'bg-[#F5E7CA]', 'no' => 'bg-[#DDEFE2]', default => 'bg-[#F5F5F5]' } }}"><span class="min-w-0 flex-1">{{ match($remaining) { 'yes' => 'Да, остались', 'no' => 'Нет, чисто', default => '—' } }}</span>@if(in_array($remaining, ['yes', 'no'], true))<x-heroicon-o-check class="size-5 shrink-0" />@endif</dd>
                            </div>
                        </dl>
                        @if($canViewPhotos && filled(data_get($report->photos, $surface)))
                            @php($photoUrl = route('antigoccia.photo', [$report, $surface]))
                            <div class="space-y-2 border-t border-[#EEEEEE] py-3" data-media-group="{{ $surface }}" data-media-title="{{ $label }}">
                                <p class="px-1 text-[15px] font-medium">Фото поверхности</p>
                                <button type="button" data-control-media data-kind="image" data-url="{{ $photoUrl }}" data-caption="{{ $label }}" x-on:click="open($el)" aria-label="Открыть фото: {{ $label }}" class="tris-mobile-press block aspect-square w-1/3 overflow-hidden rounded-[12px] bg-[#F5F5F5]">
                                    <img loading="lazy" decoding="async" class="size-full object-cover" src="{{ $photoUrl }}" alt="{{ $label }}" />
                                </button>
                            </div>
                        @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
        @if($canViewPhotos)
            <x-mobile.media-viewer label="Фото Антикапли" :download="false" />
        @endif
    </div>
    @if(app()->environment('mobiledev'))
        <x-mobile.page-action-bar :back="$back" />
    @endif
</div>
