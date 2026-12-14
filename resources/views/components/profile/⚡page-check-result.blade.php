<?php

use App\Models\ControlResponse;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public ControlResponse $controlResponse;
    public string $recommendations = '';
    public bool $editingRecommendations = false;

    public function mount(ControlResponse $controlResponse): void
    {
        $user = Auth::user();

        abort_unless(
            $controlResponse->cleaner_id === Auth::id()
            || $controlResponse->supervisor_id === Auth::id()
            || $user?->canViewAllStaffActivity(),
            403
        );

        $this->controlResponse = $controlResponse->load([
            'control',
            'cleaner',
            'supervisor',
            'apartment',
        ]);
    }

    public function editRecommendations(): void
    {
        $service = app(\App\Services\Controls\ControlRecommendations::class);
        $draft = $service->draft(Auth::user(), $this->controlResponse);
        $this->recommendations = $draft?->body ?? (string) $this->controlResponse->comment;
        $this->editingRecommendations = true;
    }

    public function saveRecommendations(bool $publish = false): void
    {
        app(\App\Services\Controls\ControlRecommendations::class)->save(
            Auth::user(), $this->controlResponse, $this->recommendations, $publish,
        );
        $this->controlResponse->refresh();
        $this->editingRecommendations = false;
        $this->recommendations = '';
    }

    protected function color(): string
    {
        return match ($this->controlResponse->result_zone) {
            'green' => '#27AE60',
            'yellow' => '#F59E0B',
            'red' => '#D92D20',
            default => '#7D7D7D',
        };
    }

    protected function zoneLabel(): string
    {
        return match ($this->controlResponse->result_zone) {
            'green' => 'Зелёная зона',
            'yellow' => 'Жёлтая зона',
            'red' => 'Красная зона',
            default => 'Без зоны',
        };
    }

    protected function errors(): array
    {
        $schema = is_array($this->controlResponse->schema_snapshot)
            ? $this->controlResponse->schema_snapshot
            : [];

        $responses = is_array($this->controlResponse->responses)
            ? $this->controlResponse->responses
            : [];

        $errors = ControlResponse::analyzeAnswers($schema, $responses)['errors'] ?? [];

        return array_map(function (array $error) use ($responses): array {
            $answer = data_get($responses, "{$error['room_index']}.{$error['question_index']}", []);
            $answer = is_array($answer) ? $answer : [];
            $error['corrective'] = is_array($answer['corrective'] ?? null)
                ? $answer['corrective']
                : ['repeats' => null, 'action' => '', 'recheck' => null];
            return $error;
        }, collect($errors)->sortByDesc('is_critical')->values()->all());
    }

    protected function roomSummary(array $errors): array
    {
        $schema = is_array($this->controlResponse->schema_snapshot)
            ? $this->controlResponse->schema_snapshot
            : [];
        return collect($schema)
            ->map(function (mixed $room, int $roomIndex) use ($errors): array {
                if (! is_array($room)) {
                    return [
                        'title' => 'Комната',
                        'total' => 0,
                        'errors' => 0,
                    ];
                }

                $title = (string) ($room['title'] ?? 'Комната');
                $roomErrors = collect($errors)->where('room_index', $roomIndex)->values();

                return [
                    'title' => $title,
                    'total' => collect($room['items'] ?? [])->count(),
                    'errors' => $roomErrors->count(),
                ];
            })
            ->values()
            ->all();
    }
};
?>

@php
    $canReturnToAll = request()->query('from') === 'all' && Auth::user()?->canViewAllStaffActivity();
    $fromChecks = request()->query('from') === 'checks';
    $backUrl = request()->query('from') === 'recommendations' && Auth::user()?->canViewAllStaffActivity() ? route('page-home', ['recommendations' => 1, 'recommendation' => $controlResponse->id]) : ($fromChecks ? route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','employeeId','apartmentId','checkerId','fillerId','completed','page','fromApartment','fromProfile']), 'is_string')) : ($canReturnToAll
        ? route('page-profile.all-checks')
        : route('page-profile.checks', $controlResponse->supervisor_id === Auth::id() ? ['tab' => 'conducted'] : [])));
@endphp

<x-slot:header>
    @if(\App\Services\MobilePreview::usesShell(request()))
        <div class="hidden"></div>
    @else
        <div class="flex h-[70px] items-center justify-between px-5">
            <a href="{{ $backUrl }}" aria-label="Назад" class="grid size-11 place-items-center rounded-full bg-[#E9E9E9] text-[#171717]"><x-heroicon-o-arrow-left class="size-5" /></a>
            <span class="text-[18px] font-medium">Контроль</span>
            <span class="size-11" aria-hidden="true"></span>
        </div>
    @endif
</x-slot:header>

@php
    $record = $controlResponse;
    $manager = Auth::user()?->canViewAllStaffActivity() ?? false;
    $tone = match ($record->result_zone) {
        'green' => 'green',
        'yellow' => 'yellow',
        'red' => $manager ? 'red' : 'yellow',
        default => 'neutral',
    };
    $resultBackground = match ($record->result_zone) {
        'green' => 'green',
        'yellow', 'red' => 'yellow',
        default => 'neutral',
    };
    $errors = $this->errors();
    $mediaItems = $record->mediaItems();
    $schema = is_array($record->schema_snapshot) ? $record->schema_snapshot : [];
    $responses = is_array($record->responses) ? $record->responses : [];
    $highlights = \App\Services\Controls\ControlResultHighlights::rooms($schema, $responses, $errors, $mediaItems);
    $errorCount = max(count($errors), (int) $record->errors_count);
    $resultText = $record->result_zone === 'green' ? 'Ошибок нет' : 'Нет детализации результата';
    // Russian plurals also apply to numbers above 20.
    if ($errorCount > 0) {
        $last = $errorCount % 10;
        $lastTwo = $errorCount % 100;
        $resultText = $errorCount.' '.(($lastTwo >= 11 && $lastTwo <= 14) ? 'ошибок' : ($last === 1 ? 'ошибка' : ($last >= 2 && $last <= 4 ? 'ошибки' : 'ошибок')));
    }
    $resultColor = match ($tone) {
        'green' => 'text-[#1F7A45]',
        'yellow' => 'text-[#9C5B12]',
        'red' => 'text-[#C53B32]',
        default => 'text-[#777777]',
    };

    $apartmentName = $record->apartment?->name ?? 'Квартира не указана';
    $coachingLinks = app(\App\Services\Controls\CoachingControlLinks::class);
    $linkedCoachings = $coachingLinks->forControl($record, auth()->user());
    $canCreateCoaching = $coachingLinks->canCreateFrom(auth()->user(), $record);
    $resume = trim((string) ($record->comment ?? ''));
    $recommendationService = app(\App\Services\Controls\ControlRecommendations::class);
    $canEditRecommendations = \Illuminate\Support\Facades\Schema::hasTable('control_recommendation_drafts')
        && $recommendationService->canEdit(auth()->user(), $record);
    $publishedRecommendationMedia = $recommendationService->media($record);
    $recommendationDraft = $canEditRecommendations ? $recommendationService->draft(auth()->user(), $record) : null;
    $canReviewEvidence = Auth::id() === $record->supervisor_id || Auth::user()?->role === 'admin';
    $hasV2Evidence = $canReviewEvidence
        && \Illuminate\Support\Facades\Schema::hasTable('focus_v2_media_uploads')
        && \App\Models\FocusV2MediaUpload::query()
        ->where('control_response_id', $record->getKey())->exists();
    $evidenceProgress = $hasV2Evidence
        ? app(\App\Services\Controls\FocusV2MediaProgress::class)->forResponse($record, false)
        : null;
@endphp

<div x-data="controlMediaGallery" data-result-background="{{ $resultBackground }}" @class(['tris-check-result min-h-full px-5 pb-8 pt-[42px] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif] sm:px-6', 'bg-[#EAF7EF]' => $resultBackground === 'green', 'bg-[#FFF4E5]' => $resultBackground === 'yellow', 'bg-[#F5F5F5]' => $resultBackground === 'neutral'])>
    <div class="mx-auto max-w-2xl space-y-4">
        <x-controls.detail-header type="control" title="Контроль"
            :date="($record->inspection_date ?? $record->cleaning_date ?? $record->created_at)?->format('d.m.Y')"
            :employee="$record->cleaner" :apartment="$apartmentName" :author="$record->supervisor" />

        <section class="space-y-3 rounded-[24px] bg-white p-4">
            <h2 class="text-[26px] font-semibold leading-8 tracking-[-0.035em] {{ $resultColor }}">{{ $resultText }}</h2>

        @if($manager)
            <div class="space-y-1 border-t border-[#EEEEEE] pt-3 text-[13px] leading-5 text-[#777777]">
                <p>{{ $this->zoneLabel() }} · Штрафные баллы: {{ (int) $record->penalty_points }}</p>
                @if(filled($record->result_zone_reason))<p class="break-words">{{ $record->result_zone_reason }}</p>@endif
            </div>
        @endif
        </section>
        @if($resume !== '' || $canEditRecommendations || count($publishedRecommendationMedia))
            <section class="space-y-3 rounded-[24px] bg-white p-4" id="recommendations" x-data="{ body: @js($canEditRecommendations ? ($recommendationDraft?->body ?? $resume) : ''), saving: false, error: '', async save(publish) { if (this.saving || (publish && !this.body.trim())) return; this.saving=true; this.error=''; try { const response=await fetch(@js($canEditRecommendations ? route('control-recommendations.save', $record) : ''), {method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify({body:this.body,publish})}); if(!response.ok){const data=await response.json().catch(()=>({}));this.error=Object.values(data.errors||{}).flat()[0]||'Не удалось сохранить рекомендации.';return;} this.$refs.recommendationEditor.close(); window.location.reload(); } catch(e){this.error='Не удалось сохранить. Попробуйте ещё раз.';} finally{this.saving=false;} } }">
                <h2 class="text-lg font-semibold">Рекомендации</h2>
                @if($resume !== '')
                    <p class="whitespace-pre-wrap break-words text-[15px] leading-6">{{ $resume }}</p>
                @endif
                @if(count($publishedRecommendationMedia))
                    <div class="grid grid-cols-2 gap-2">
                        @foreach($publishedRecommendationMedia as $media)
                            <div class="min-w-0 overflow-hidden rounded-xl bg-[#F5F5F5]">
                                @if(str_starts_with($media['mime'], 'video/'))
                                    <video controls playsinline preload="metadata" src="{{ $media['url'] }}" class="aspect-video w-full object-contain"></video>
                                @else
                                    <a href="{{ $media['url'] }}" target="_blank" rel="noopener"><img src="{{ $media['url'] }}" alt="{{ $media['name'] }}" loading="lazy" class="aspect-square w-full object-cover"></a>
                                @endif
                                <a href="{{ $media['url'] }}" target="_blank" rel="noopener" class="block truncate p-2 text-xs">{{ $media['name'] }}</a>
                            </div>
                        @endforeach
                    </div>
                @endif
                @if($canEditRecommendations)
                    @if($recommendationDraft)
                        <p class="text-sm text-[#9C5B12]">Ожидают публикации · в планере</p>
                    @endif
                    <button type="button" class="min-h-11 rounded-full bg-[#F1F5F9] px-4 font-semibold text-[#285B86]" @click="error=''; $refs.recommendationEditor.showModal()">{{ $recommendationDraft ? 'Продолжить заполнение' : ($resume !== '' ? 'Редактировать' : 'Добавить рекомендации') }}</button>
                    <x-mobile.bottom-sheet title="Рекомендации" ref="resultRecommendations" x-ref="recommendationEditor" wire:ignore.self>
                        <textarea x-model="body" rows="5" maxlength="2000" aria-label="Рекомендации" placeholder="Почему возникла ошибка, как правильно выполнить работу и избежать её повторения?" class="w-full rounded-[18px] border-0 bg-[#F5F5F5] p-3 text-base" :disabled="saving"></textarea>
                        <p x-show="error" x-text="error" role="alert" class="mt-2 text-sm text-[#B42318]"></p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <button type="button" :disabled="saving" @click="save(false)" class="min-h-11 rounded-full bg-[#F1F5F9] px-4 font-semibold">Сохранить черновик</button>
                            <button type="button" :disabled="saving || !body.trim()" @click="save(true)" class="min-h-11 rounded-full bg-[#285B86] px-4 font-semibold text-white">Отправить</button>
                        </div>
                    </x-mobile.bottom-sheet>
                @endif
            </section>
        @endif


        @if($highlights->isNotEmpty())
            <section aria-label="Замечания и материалы" class="space-y-5">
                @foreach($highlights as $roomEntries)
                    <section class="space-y-3">
                        <h3 class="text-[20px] font-semibold leading-6 tracking-[-0.02em]">{{ $roomEntries->first()['room_title'] }}</h3>
                        <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-3.5 py-1">
                        @foreach($roomEntries as $entry)
                            @php
                                $finding = $entry['finding'];
                                $corrective = $entry['corrective'];
                            @endphp
                            <div class="space-y-2.5 py-3" data-control-highlight="{{ $entry['key'] }}">
                                <div>
                                    <p class="break-words text-[16px] font-semibold leading-[1.4]">{{ $entry['question'] }}</p>
                                    @if($entry['answer'] !== '—')
                                        <p class="mt-2 flex min-h-12 items-center gap-3 whitespace-pre-wrap break-words rounded-[15px] px-2.5 py-3 text-[15px] font-medium leading-[1.4] {{ $finding ? 'bg-[#F5E7CA] '.$resultColor : 'bg-[#F5F5F5] text-[#2A1F1A]' }}"><span class="min-w-0 flex-1">{{ $entry['answer'] }}</span><x-heroicon-o-check class="size-5 shrink-0" /></p>
                                    @endif
                                    @if($entry['custom'] !== '')
                                        <p class="mt-1 whitespace-pre-wrap break-words text-[14px] leading-5 text-[#444444]">{{ $entry['custom'] }}</p>
                                    @endif
                                    @if(!empty($finding['is_critical']))
                                        <p class="mt-1 text-[12px] font-medium {{ $manager ? 'text-[#C53B32]' : 'text-[#9C5B12]' }}">Критическая ошибка</p>
                                    @endif
                                    @if($manager && $finding)
                                        <p class="mt-1 text-[12px] text-[#777777]">Штраф: {{ (int) ($finding['penalty_points'] ?? 0) }}</p>
                                    @endif
                                </div>
                                @if($entry['media'])
                                    <x-controls.detail-media :item="$entry['media']" />
                                @endif
                                @if($entry['action'] !== '')
                                    <div class="space-y-1">
                                        <p class="text-[12px] text-[#777777]">Корректирующие действия</p>
                                        <p class="whitespace-pre-wrap break-words text-[14px] leading-5 text-[#555555]">{{ $entry['action'] }}</p>
                                    </div>
                                @endif
                                @if(!empty($corrective['repeats']) || !empty($corrective['recheck']))
                                    <p class="text-[13px] leading-5 text-[#777777]">
                                        @if(!empty($corrective['repeats']))Повторная ошибка.@endif
                                        @if(!empty($corrective['recheck'])) Повторный контроль необходим.@endif
                                    </p>
                                @endif
                            </div>
                        @endforeach
                        </div>
                    </section>
                @endforeach
            </section>
        @endif

        @if($errorCount > count($errors))
            <p class="text-[14px] text-[#777777]">Часть подробностей ошибок в этой записи не сохранилась.</p>
        @endif

        @if($hasV2Evidence && $evidenceProgress['state'] !== 'complete')
            <a href="{{ route('page-checks.control.focus-v2.review', $record) }}" class="tris-mobile-press flex items-center justify-between gap-3 rounded-[24px] bg-white p-4 text-[14px]">
                <span>
                    <span class="block font-medium">{{ $evidenceProgress['state'] === 'needs_review' ? 'Вложения требуют проверки' : 'Фото и видео догружаются' }}</span>
                    <span class="mt-1 block text-xs text-[#777777]">Прикреплено: {{ $evidenceProgress['attached'] }}, ожидается: {{ $evidenceProgress['pending'] + $evidenceProgress['ready_to_attach'] }}, отменено: {{ $evidenceProgress['cancelled'] }}</span>
                </span>
                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
            </a>
        @elseif($hasV2Evidence)
            <a href="{{ route('page-checks.control.focus-v2.review', $record) }}" class="flex items-center justify-between gap-3 rounded-[24px] bg-white p-4 text-[14px]">Фото и видео · всё сохранено <x-heroicon-o-chevron-right class="size-4 text-[#777777]" /></a>
        @endif

        @if($linkedCoachings->isNotEmpty() || $canCreateCoaching)
            <x-controls.detail-section title="Коучинг" >
                @forelse($linkedCoachings as $linkedCoaching)
                    <a href="{{ route('page-coachings.show', ['coaching' => $linkedCoaching, 'from_control' => $record->id]) }}" wire:navigate class="tris-mobile-press flex items-start gap-3 py-2">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[15px] font-medium">{{ $linkedCoaching->inspection_date?->format('d.m.Y') ?? 'Дата не указана' }} · {{ $linkedCoaching->supervisor?->name ?? 'Супервайзер не указан' }}</span>
                            <span class="mt-1 block line-clamp-3 break-words text-[14px] leading-5 text-[#555555]">{{ $linkedCoaching->description }}</span>
                        </span>
                        <x-heroicon-o-chevron-right class="mt-1 size-4 shrink-0 text-[#777777]" />
                    </a>
                @empty
                    <p class="text-[14px] leading-5 text-[#777777]">По этому контролю ещё не проводился.</p>
                @endforelse
                @if($canCreateCoaching && !\App\Services\MobilePreview::usesShell(request()))
                    <a href="{{ route('page-coachings.create', ['control_response' => $record->id]) }}" wire:navigate class="tris-mobile-press flex min-h-11 items-center justify-center rounded-full bg-[#78B3F5] px-4 text-[14px] font-semibold text-[#183C61]">Провести коучинг</a>
                @endif
            </x-controls.detail-section>
        @endif

        @if($mediaItems !== [])
            <x-mobile.media-viewer label="Фото и видео контроля" />
        @endif
    </div>
    @if(\App\Services\MobilePreview::usesShell(request()))
        <x-mobile.page-action-bar :back="$backUrl" :class="$canCreateCoaching ? 'tris-request-actions' : ''">
            @if($canCreateCoaching)
                <a href="{{ route('page-coachings.create', ['control_response' => $record->id]) }}" wire:navigate class="tris-action-primary whitespace-nowrap">Провести коучинг</a>
            @endif
        </x-mobile.page-action-bar>
    @endif
</div>
