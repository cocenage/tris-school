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
    $back = route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','page']), 'is_string'));
    $canViewPhotos = app(ApartmentAccessService::class)->canView(auth()->user(), $report->apartment);
@endphp

<x-slot:header>
    <div class="flex h-[70px] items-center gap-3 px-4">
        <a href="{{ $back }}" aria-label="Назад к контролям" class="grid size-11 place-items-center rounded-full bg-[#EFF1F3]"><x-heroicon-o-arrow-left class="size-5" /></a>
        <span class="text-[18px]">Антикапля</span>
    </div>
</x-slot:header>

<div class="min-h-full bg-[#F5F5F5] px-5 pb-10 pt-6 text-[#171717]">
    <div class="mx-auto max-w-2xl space-y-3">
        <x-mobile.page-header :title="$report->apartment?->name ?? 'Антикапля'" :subtitle="$report->cleaning_date?->format('d.m.Y')" />
        <div class="rounded-[24px] bg-white p-4 text-sm">
            <p>Заполнил · {{ $report->user?->name ?? $report->cleaner_name ?? '—' }}</p>
            @if($report->days_since_previous_cleaning !== null)<p class="mt-2 text-[#777777]">Дней после обработки: {{ $report->days_since_previous_cleaning }}</p>@endif
        </div>
        @foreach(AntigocciaAssessment::SURFACES as $surface => $label)
            <div class="rounded-[24px] bg-white p-4">
                <h2 class="font-semibold">{{ $label }}</h2>
                <dl class="mt-3 space-y-2 text-sm">
                    <div><dt class="text-[#777777]">Степень загрязнения</dt><dd>{{ data_get($report->answers, "$surface.dirt") ?? '—' }}</dd></div>
                    <div><dt class="text-[#777777]">Удаление</dt><dd>{{ AntigocciaAssessment::removalLabel(data_get($report->answers, "$surface.removal")) }}</dd></div>
                    <div><dt class="text-[#777777]">Остались загрязнения</dt><dd>{{ match(data_get($report->answers, "$surface.remaining")) { 'yes' => 'Да', 'no' => 'Нет', default => '—' } }}</dd></div>
                </dl>
                @if($canViewPhotos && filled(data_get($report->photos, $surface)))
                    <a href="{{ route('antigoccia.photo', [$report, $surface]) }}" class="mt-3 block"><img loading="lazy" class="max-h-60 w-full rounded-xl object-contain" src="{{ route('antigoccia.photo', [$report, $surface]) }}" alt="{{ $label }}" /></a>
                @endif
            </div>
        @endforeach
    </div>
</div>
