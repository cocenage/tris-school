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
    $mobileFocus = \App\Services\MobilePreview::usesShell(request());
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
        @php
            $openingDate = \Carbon\CarbonImmutable::now('Europe/Rome')->locale('ru');
            $plannerArrival = in_array(request()->query('planner'), ['tasks', 'calendar'], true);
            $arrivalDate = request()->query('planner') === 'tasks' ? request()->query('from_shift') : request()->query('day');
            if ($plannerArrival && is_string($arrivalDate) && validator(['date' => $arrivalDate], ['date' => ['date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31']])->passes()) {
                $openingDate = \Carbon\CarbonImmutable::parse($arrivalDate, 'Europe/Rome')->locale('ru');
            }
            $openingSegments = $preview ? [] : app(\App\Services\Pulse\PulseComposer::class)->greetingSegments(auth()->user()->greetingName(), $openingDate);
            $openingAvatar = $preview ? null : auth()->user()->avatar_url;
            $openingInitial = $preview ? '' : mb_strtoupper(mb_substr(auth()->user()->greetingName(), 0, 1));
        @endphp
        <div class="tris-focus-island" wire:ignore data-tris-pulse data-focus="true" @unless(request()->query('widget') || request()->query('planner')) data-focus-opening @endunless
            data-endpoint="{{ route('focus.pulse', ['focus' => 1], false) }}"
            @unless($preview) data-journal-endpoint="{{ route('focus.journal', [], false) }}" data-avatar="{{ $openingAvatar }}" data-focus-user="{{ auth()->id() }}:{{ auth()->user()->role }}" data-focus-greeting="{{ json_encode($openingSegments, JSON_INVALID_UTF8_SUBSTITUTE) }}" @endunless>
            <template data-focus-icon="task"><x-mobile.dock-icon name="approved" /></template>
            @foreach(array_keys(\App\Models\Task::TYPES) as $taskType)
                <template data-focus-icon="task_{{ $taskType }}"><x-mobile.task-icon :type="$taskType" /></template>
            @endforeach
            <template data-focus-icon="task_shift_plan"><x-mobile.task-icon type="shift_plan" /></template>
            <template data-focus-icon="task_tea"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 8h13v6a5 5 0 0 1-5 5h-3a5 5 0 0 1-5-5V8Z" fill="#B5B5B5"/><path d="M4 8h13v6a5 5 0 0 1-5 5h-3a5 5 0 0 1-5-5V8Zm13 1h2a2.5 2.5 0 0 1 0 5h-2M3 21h16M8 3v2m4-2v2" stroke="#222" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg></template>
            <template data-focus-icon="task_shift_close"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M19.7 14.8A8.8 8.8 0 0 1 9.2 4.3 8.9 8.9 0 1 0 19.7 14.8Z" fill="#222"/><path d="M17 3.5v5m-2.5-2.5h5m2 3v3m-1.5-1.5h3" stroke="#B5B5B5" stroke-width="1.6" stroke-linecap="round"/></svg></template>
            <template data-focus-icon="control"><x-mobile.dock-icon name="approved" /></template>
            <template data-focus-icon="request"><x-mobile.dock-icon name="clipboard" /></template>
            <template data-focus-icon="calendar"><x-mobile.request-icon type="schedule" /></template>
            <template data-focus-icon="sun"><x-mobile.request-icon type="day_off" /></template>
            <template data-focus-icon="day_off"><x-mobile.request-icon type="day_off" /></template>
            <template data-focus-icon="vacation"><x-mobile.request-icon type="vacation" /></template>
            <template data-focus-icon="inventory"><x-mobile.request-icon type="inventory" /></template>
            <template data-focus-icon="finance"><x-mobile.request-icon type="salary" /></template>
            <template data-focus-icon="birthday"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="12" width="18" height="9" rx="2.5" fill="#B5B5B5"/><path d="M3 16h18M8 12V8m4 4V8m4 4V8" stroke="#222" stroke-width="1.8" stroke-linecap="round"/><path d="M8 3c-3 3 3 4 0 0Zm4 0c-3 3 3 4 0 0Zm4 0c-3 3 3 4 0 0Z" fill="#222"/></svg></template>
            <template data-focus-icon="anniversary"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="8" width="18" height="13" rx="3" fill="#B5B5B5"/><path d="M9 8V5h6v3m-12 5h18m-10 0v3h2v-3" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></template>
            <template data-focus-icon="holiday"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="10" width="18" height="11" rx="2" fill="#B5B5B5"/><rect x="2" y="7" width="20" height="5" rx="1.5" fill="#222"/><path d="M12 8v13m0-14c-7 0-7-6-3-4 2 1 3 4 3 4Zm0 0c7 0 7-6 3-4-2 1-3 4-3 4Z" stroke="#222" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></template>
            <template data-focus-icon="strike"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="4" y="3" width="16" height="17" rx="4" fill="#B5B5B5"/><rect x="7" y="6" width="10" height="6" rx="1.5" fill="#222"/><path d="m8 20-2 2m10-2 2 2M8 16h1m6 0h1" stroke="#222" stroke-width="2" stroke-linecap="round"/></svg></template>
            <template data-focus-icon="peak"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 16h4v5H3zm7-5h4v10h-4zm7-5h4v15h-4z" fill="#B5B5B5"/><path d="m3 12 6-5 4 2 7-6m-5 0h5v5" stroke="#222" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></template>
            <div @class(['tris-focus-prelude', 'is-planner-arrival' => $plannerArrival]) data-focus-prelude aria-hidden="true">
                <div class="tris-focus-prelude-date">
                    <div class="tris-focus-prelude-weekday">{{ $openingDate->translatedFormat('l') }}</div>
                    <div class="tris-focus-prelude-meta"><span>{{ $openingDate->translatedFormat('j F') }}</span>@if($openingDate->year !== now('Europe/Rome')->year)<span>{{ $openingDate->year }}</span>@endif</div>
                </div>
                <div class="tris-focus-prelude-copy">@foreach($openingSegments as $segment)<span @class(['tris-focus-prelude-name' => $segment['id'] === 'name'])>@if($segment['id'] === 'name')<span class="tris-focus-prelude-avatar"><span>{{ $openingInitial }}</span>@if($openingAvatar)<img src="{{ $openingAvatar }}" alt="">@endif</span>@endif{{ $segment['text'] }}</span>@endforeach</div>
                <div class="tris-focus-prelude-panel"></div>
            </div>
        </div>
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
