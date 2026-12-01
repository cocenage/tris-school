<?php

use App\Models\Instruction;
use Livewire\Component;

new class extends Component {
    public function getLatestInstructionsProperty()
    {
        return Instruction::query()
            ->with('category')
            ->where('status', 'published')
            ->where('is_public', true)
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->limit(8)
            ->get();
    }
};
?>
@php
    $mobileFocus = app()->environment('mobiledev') && auth()->user()?->isApproved();
    $preview = app(\App\Services\RolePreviewContext::class)->isActive();
@endphp
<x-slot:header>
    @unless($mobileFocus)
        <livewire:search.search-bar />
    @else
        <span class="hidden" aria-hidden="true"></span>
    @endunless
</x-slot:header>
<div @class(['tris-focus-root' => $mobileFocus])>
    @if($mobileFocus)
        <div class="tris-focus-island" data-guide-target="academy-focus" wire:ignore data-tris-pulse data-focus="true"
            data-endpoint="{{ route('focus.pulse', ['focus' => 1], false) }}"
            @unless($preview) data-journal-endpoint="{{ route('focus.journal', [], false) }}" data-avatar="{{ auth()->user()?->avatar_url }}" @endunless>
            <template data-focus-icon="task"><x-mobile.dock-icon name="approved" /></template>
            <template data-focus-icon="control"><x-mobile.dock-icon name="approved" /></template>
            <template data-focus-icon="request"><x-mobile.dock-icon name="clipboard" /></template>
            <template data-focus-icon="calendar"><x-mobile.request-icon type="schedule" /></template>
            <template data-focus-icon="sun"><x-mobile.request-icon type="day_off" /></template>
            <template data-focus-icon="inventory"><x-mobile.request-icon type="inventory" /></template>
            <div class="px-5 pt-10 text-[#858585]">Загрузка Пульса…</div>
        </div>
        @unless($preview)
            <x-ui.guide guide-key="academy-welcome-v1" mode="spotlight" :steps="app(\App\Services\AcademyHelp::class)->tour()" :force="request()->query('tour') === '1'" mascot />
        @endunless
    @else
    @if(auth()->user()?->isApproved() && !app(\App\Services\RolePreviewContext::class)->isActive())
        <div wire:ignore data-tris-pulse data-endpoint="{{ route('focus.pulse', [], false) }}"></div>
    @endif

    <div class="flex gap-[10px] p-[20px] overflow-x-auto no-scrollbar">

        {{-- Все инструкции --}}
        <a
            href="{{ route('page-home.instructions') }}"
            class="w-[42vw] min-w-[150px] max-w-[200px] aspect-square shrink-0 flex flex-col justify-end overflow-hidden rounded-[30px] bg-[#E1E1E1] p-[15px]"
        >
            <div class="text-[16px] leading-tight ">
                Все инструкции
            </div>
        </a>

        {{-- Последние инструкции --}}
        @foreach ($this->latestInstructions as $instruction)
            <a
                href="{{ route('page-home.instructions.single', $instruction) }}"
                class="w-[42vw] min-w-[150px] max-w-[200px] aspect-square shrink-0 flex flex-col justify-end overflow-hidden rounded-[30px] bg-[#E1E1E1] p-[15px]"
            >
                <div>
                    @if ($instruction->category)
                        <div class="mb-1 text-[11px] font-medium text-[#4B5563]/70">
                            {{ $instruction->category->title }}
                        </div>
                    @endif

                    <div class="line-clamp-3 text-[16px] leading-tight">
                        {{ $instruction->title }}
                    </div>
                </div>
            </a>
        @endforeach

    </div>
    @endif
</div>
