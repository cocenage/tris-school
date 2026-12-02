<?php

use App\Models\Coaching;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component
{
    public Coaching $coaching;

    public function mount(Coaching $coaching): void
    {
        $user = Auth::user();
        abort_unless($user && ($user->canViewAllStaffActivity()
            || ($user->role === 'supervisor' && (int) $coaching->supervisor_id === (int) $user->id)
            || ($user->role === 'cleaner' && (int) $coaching->user_id === (int) $user->id)), 403);
        $this->coaching = $coaching->load(['cleaner', 'supervisor', 'control', 'apartment']);
    }
};
?>

@php
    $isOwnCoaching = (int) $coaching->user_id === (int) auth()->id();
    $fromOwnStatistics = $isOwnCoaching && request()->query('stats_view') === 'quality';
    $fromChecks = request()->query('from') === 'checks';
    $backUrl = $fromChecks ? route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','employeeId','apartmentId','checkerId','fillerId','completed','page','fromApartment','fromProfile']), 'is_string')) : ($fromOwnStatistics ? route('page-profile.checks') : route('page-coachings.history'));
    $historyUrl = match (true) {
        $fromChecks => $backUrl,
        ! $fromOwnStatistics && auth()->user()->canViewAllStaffActivity() => route('page-profile.employee-history', $coaching->user_id),
        $isOwnCoaching => route('page-profile.checks'),
        default => $backUrl,
    };
@endphp

<x-slot:header>
    @if(app()->environment('mobiledev'))
        <div class="hidden"></div>
    @else
        <div class="flex h-[70px] items-center justify-between px-5">
            <a href="{{ $backUrl }}" aria-label="Назад" class="grid size-11 place-items-center rounded-full bg-[#E9E9E9] text-[#171717]"><x-heroicon-o-arrow-left class="size-5" /></a>
            <span class="text-[18px] font-medium">Коучинг</span>
            <span class="size-11" aria-hidden="true"></span>
        </div>
    @endif
</x-slot:header>

<div data-result-background="neutral" class="tris-check-result min-h-full bg-white px-5 pb-8 pt-[42px] text-[#171717]">
    <div class="mx-auto max-w-2xl space-y-6">
        <x-controls.detail-header type="coaching" title="Коучинг"
            :date="($coaching->conducted_date ?? $coaching->created_at)?->format('d.m.Y')"
            :employee="$coaching->cleaner" :apartment="$coaching->apartment?->name" :author="$coaching->supervisor" />

        <x-controls.detail-section title="Что разобрали">
            <p class="whitespace-pre-wrap break-words text-[15px] leading-6 text-[#444444]">{{ $coaching->description ?: 'Описание не сохранилось в исторической записи.' }}</p>
        </x-controls.detail-section>
        @if($coaching->control)
            <x-controls.detail-section title="Связанный контроль">
                <p class="break-words text-[15px] leading-6 text-[#444444]">{{ $coaching->control->name ?: 'Контроль #'.$coaching->control->id }}</p>
            </x-controls.detail-section>
        @endif
        @unless($historyUrl === $backUrl)
            <a href="{{ $historyUrl }}" @if(app()->environment('mobiledev')) wire:navigate @endif class="tris-mobile-press flex items-center justify-between border-t border-black/10 py-3 text-[15px] font-medium">История сотрудника <x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></a>
        @endunless
    </div>
    @if(app()->environment('mobiledev'))
        <x-mobile.page-action-bar :back="$backUrl" />
    @endif
</div>
