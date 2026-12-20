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
    $coachingMaterials = auth()->user()->canViewAllStaffActivity() && auth()->user()->is_active
        && ! app(\App\Services\RolePreviewContext::class)->isActive()
        && \Illuminate\Support\Facades\Schema::hasTable('coaching_media')
        ? \App\Models\CoachingMedia::query()->where('coaching_id', $coaching->id)->whereNotNull('mime')->orderBy('id')->get()
        : collect();
    $linkedControls = app(\App\Services\Controls\CoachingControlLinks::class)->forCoaching($coaching, auth()->user());
    $isOwnCoaching = (int) $coaching->user_id === (int) auth()->id();
    $fromOwnStatistics = $isOwnCoaching && request()->query('stats_view') === 'quality';
    $fromChecks = request()->query('from') === 'checks';
    $backUrl = $fromChecks ? route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','employeeId','apartmentId','checkerId','fillerId','completed','page','fromApartment','fromProfile']), 'is_string')) : ($fromOwnStatistics ? route('page-profile.checks') : route('page-coachings.history'));
    $fromControlId = request()->query('from_control');
    if (is_string($fromControlId) && ctype_digit($fromControlId) && ($backControl = $linkedControls->firstWhere('id', (int) $fromControlId))) {
        $backUrl = route('page-profile.checks.result', $backControl);
    }
    $historyUrl = match (true) {
        $fromChecks => $backUrl,
        ! $fromOwnStatistics && auth()->user()->canViewAllStaffActivity() => route('page-checks', ['employeeId' => (string) $coaching->user_id]),
        $isOwnCoaching => route('page-profile.checks'),
        default => $backUrl,
    };
@endphp

<x-slot:header>
    @if(\App\Services\MobilePreview::usesShell(request()))
        <div class="hidden"></div>
    @else
        <div class="flex h-[70px] items-center justify-between px-5">
            <a href="{{ $backUrl }}" aria-label="Назад" class="grid size-11 place-items-center rounded-full bg-[#E9E9E9] text-[#171717]"><x-heroicon-o-arrow-left class="size-5" /></a>
            <span class="text-[18px] font-medium">Коучинг</span>
            <span class="size-11" aria-hidden="true"></span>
        </div>
    @endif
</x-slot:header>

<div x-data="controlMediaGallery" data-result-background="neutral" class="tris-check-result min-h-full bg-[#F5F5F5] px-5 pb-8 pt-[42px] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif] sm:px-6">
    <div class="mx-auto max-w-2xl space-y-4">
        <x-controls.detail-header type="coaching" title="Коучинг" :structured="true"
            :date="($coaching->conducted_date ?? $coaching->created_at)?->format('d.m.Y')"
            :employee="$coaching->cleaner" :apartment="$coaching->apartment?->name" :author="$coaching->supervisor" />

        <x-controls.detail-section :compact="true" title="Что разобрали">
            <p class="whitespace-pre-wrap break-words text-[16px] leading-6 text-[#2A1F1A]">{{ $coaching->description ?: 'Описание не сохранилось в исторической записи.' }}</p>
        </x-controls.detail-section>
            @if($coachingMaterials->isNotEmpty())
                <x-controls.detail-section :compact="true" title="Фото и видео">
                    <div data-media-group="coaching" data-media-title="Фото и видео коучинга" class="grid grid-cols-3 gap-2">
                        @foreach($coachingMaterials as $material)
                            @php $materialUrl = route('coaching-media.show', [$coaching, $material]); @endphp
                            <button type="button" data-control-media data-url="{{ $materialUrl }}" data-kind="{{ str_starts_with($material->mime, 'video/') ? 'video' : 'image' }}" data-caption="{{ $material->original_name }}" x-on:click="open($el)" aria-haspopup="dialog" class="tris-mobile-press min-w-0 overflow-hidden rounded-xl bg-[#F5F5F5] text-[#777777]">
                                @if(str_starts_with($material->mime, 'video/'))
                                    <span class="grid aspect-square place-content-center justify-items-center gap-1 text-xs"><x-heroicon-o-play-circle class="size-8" />Видео</span>
                                @else
                                    <img src="{{ $materialUrl }}" alt="{{ $material->original_name }}" loading="lazy" class="aspect-square w-full object-cover" />
                                @endif
                                <span class="block truncate p-2 text-xs">{{ $material->original_name }}</span>
                            </button>
                        @endforeach
                    </div>
                    <x-mobile.media-viewer label="Фото и видео коучинга" />
                </x-controls.detail-section>
            @endif
        @if($linkedControls->isNotEmpty())
            <x-controls.detail-section :compact="true" title="Исходный контроль">
                @foreach($linkedControls as $source)
                    @php
                        $sourceErrors = \App\Models\ControlResponse::analyzeAnswers($source->schema_snapshot ?? [], $source->responses ?? [])['errors'] ?? [];
                        $sourceDate = $source->inspection_date ?? $source->cleaning_date ?? $source->created_at;
                    @endphp
                    <section class="space-y-3 border-b border-[#EEEEEE] pb-4 last:border-0 last:pb-0">
                        <a href="{{ route('page-profile.checks.result', $source) }}" wire:navigate class="tris-mobile-press flex items-center justify-between gap-3">
                            <span class="min-w-0">
                                <span class="block break-words text-[15px] font-medium">{{ $source->apartment?->name ?? 'Контроль' }}</span>
                                <span class="mt-1 block text-[13px] text-[#777777]">{{ $sourceDate?->format('d.m.Y') }}</span>
                            </span>
                            <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
                        </a>
                        @foreach(collect($sourceErrors)->groupBy('room_index') as $roomErrors)
                            <div class="space-y-2">
                                <p class="text-[14px] font-medium text-[#777777]">{{ $roomErrors->first()['room_title'] ?? 'Комната' }}</p>
                                @foreach($roomErrors as $error)
                                    <div>
                                        <p class="break-words text-[15px] font-medium leading-5">{{ $error['question'] ?? 'Вопрос' }}</p>
                                        <p class="mt-2 flex min-h-12 items-center gap-3 rounded-[15px] bg-[#F5E7CA] px-2.5 py-3 text-[15px] font-medium leading-[1.4] text-[#2A1F1A]"><span class="min-w-0 flex-1 break-words">{{ $error['selected_label'] ?? '—' }}</span><x-heroicon-o-check class="size-5 shrink-0" /></p>
                                    </div>
                                @endforeach
                            </div>
                        @endforeach
                        @if($sourceErrors === [])
                            <p class="text-[14px] text-[#777777]">{{ $source->result_zone === 'green' ? 'Ошибок нет' : 'Детализация ошибок отсутствует.' }}</p>
                        @endif
                    </section>
                @endforeach
            </x-controls.detail-section>
        @elseif($coaching->control)
            <x-controls.detail-section :compact="true" title="Шаблон контроля">
                <p class="break-words text-[15px] leading-6 text-[#444444]">{{ $coaching->control->name ?: 'Контроль #'.$coaching->control->id }}</p>
            </x-controls.detail-section>
        @endif
        @unless($historyUrl === $backUrl)
            <a href="{{ $historyUrl }}" @if(\App\Services\MobilePreview::usesShell(request())) wire:navigate @endif class="tris-mobile-press flex items-center justify-between rounded-[24px] bg-white p-4 text-[15px] font-medium">Контроли сотрудника <x-heroicon-o-chevron-right class="size-4 text-[#999999]" /></a>
        @endunless
    </div>
    @if(\App\Services\MobilePreview::usesShell(request()))
        <x-mobile.page-action-bar :back="$backUrl" />
    @endif
</div>
