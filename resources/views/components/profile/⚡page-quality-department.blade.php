<?php

use App\Services\QualityDepartment;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public ?int $memberId = null;

    public function boot(): void
    {
        abort_unless(QualityDepartment::canView(auth()->user()), 403);
    }

    public function mount(): void
    {
        $member = request()->query('member');
        if ($member !== null) {
            abort_unless(is_string($member) && ctype_digit($member) && strlen($member) <= 18, 404);
            $this->memberId = (int) $member;
        }
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

@php
    $members = app(QualityDepartment::class)->members(auth()->user(), $memberId);
    abort_if($memberId !== null && $members->isEmpty(), 404);
@endphp

<div class="tris-mobile-requests min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#171717]">
    <div class="mx-auto max-w-[640px]">
        <x-mobile.page-header title="Отдел качества" class="mb-4" />
        <p class="mb-8 max-w-[420px] text-[15px] leading-6 text-[#777777]">Ваша команда поддержки, обучения и контроля качества.</p>
        @if($members->count() > 1)
            <div class="tris-scroll-tabs -mx-5 flex snap-x snap-mandatory items-start gap-3 overflow-x-auto px-5 pb-2 [scroll-padding-inline:20px]"
                data-no-page-swipe role="region" aria-label="Супервайзеры отдела качества" tabindex="0">
                @foreach($members as $member)
                    <x-mobile.quality-member-card :member="$member" wire:key="quality-member-{{ $member['id'] }}"
                        class="w-[calc(100%_-_12px)] min-w-0 shrink-0 snap-start" />
                @endforeach
            </div>
        @elseif($members->isNotEmpty())
            <x-mobile.quality-member-card :member="$members->first()" />
        @else
            <x-mobile.empty-state title="Пока нет сотрудников" description="Здесь появится команда отдела качества." />
        @endif
    </div>
    <x-mobile.page-action-bar :back="$memberId !== null ? route('page-quality-department') : route('page-menu')" />
</div>
