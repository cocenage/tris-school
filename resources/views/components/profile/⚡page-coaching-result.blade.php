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
    $backUrl = $fromChecks ? route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','employeeId','apartmentId','checkerId','fillerId','completed','page','fromApartment']), 'is_string')) : ($fromOwnStatistics ? route('page-profile.checks') : route('page-coachings.history'));
    $historyUrl = match (true) {
        $fromChecks => $backUrl,
        ! $fromOwnStatistics && auth()->user()->canViewAllStaffActivity() => route('page-profile.employee-history', $coaching->user_id),
        $isOwnCoaching => route('page-profile.checks'),
        default => $backUrl,
    };
@endphp

<x-slot:header>
    @if(\App\Services\AcademyUi::enabled(request()))
        <div class="hidden"></div>
    @else
        <div class="flex h-[70px] items-center justify-between px-5">
            <a href="{{ $backUrl }}" aria-label="Назад" class="grid size-11 place-items-center rounded-full bg-[#E9E9E9] text-[#171717]"><x-heroicon-o-arrow-left class="size-5" /></a>
            <span class="text-[18px] font-medium">Коучинг</span>
            <span class="size-11" aria-hidden="true"></span>
        </div>
    @endif
</x-slot:header>

<div class="min-h-full bg-[#F5F5F5] px-5 pb-28 pt-[42px] text-[#171717]">
    <div class="mx-auto max-w-2xl space-y-6">
        <x-mobile.page-header title="Коучинг" />
        <x-controls.detail-summary type="coaching" :employee="$coaching->cleaner?->name" :apartment="$coaching->apartment?->name"
            :author="$coaching->supervisor?->name" :date="($coaching->conducted_date ?? $coaching->created_at)?->format('d.m.Y')"
            :fields="$coaching->control ? ['Связанный контроль' => ($coaching->control->name ?: 'Контроль #'.$coaching->control->id)] : []" />
        @foreach(['Досье сотрудника' => $coaching->cleaner, 'Досье супервайзера' => $coaching->supervisor] as $label => $person)
            @if(\App\Services\EmployeeDossier::canView(auth()->user(), $person))
                <a href="{{ route('page-users.show', ['employee' => $person->id, 'tab' => 'dossier']) }}" wire:navigate class="flex min-h-11 items-center gap-3 border-b border-[#DADADA] pb-2 text-[14px] font-medium">
                    <x-heroicon-o-identification class="size-6 shrink-0"/>
                    <span class="min-w-0 flex-1">{{ $label }}<span class="block break-words text-[12px] font-normal text-[#777777]">{{ $person->name }}</span></span>
                    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]"/>
                </a>
            @endif
        @endforeach

        <x-controls.detail-section title="Что разобрали">
            <p class="rounded-[24px] bg-white p-4 whitespace-pre-wrap break-words text-[14px] leading-6">{{ $coaching->description ?: 'Описание не сохранилось в исторической записи.' }}</p>
        </x-controls.detail-section>
        @unless($historyUrl === $backUrl)
            <a href="{{ $historyUrl }}" @if(\App\Services\AcademyUi::enabled(request())) wire:navigate @endif class="tris-mobile-card-press flex items-center justify-between rounded-[24px] bg-white p-4 text-[14px] font-medium">История сотрудника <x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></a>
        @endunless
    </div>
    @if(\App\Services\AcademyUi::enabled(request()))
        <x-mobile.page-action-bar :back="$backUrl" />
    @endif
</div>
