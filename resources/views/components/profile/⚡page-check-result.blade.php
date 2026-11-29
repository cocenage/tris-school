<?php

use App\Models\ControlResponse;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public ControlResponse $controlResponse;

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
    $backUrl = $fromChecks ? route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','page']), 'is_string')) : ($canReturnToAll
        ? route('page-profile.all-checks')
        : route('page-profile.checks', $controlResponse->supervisor_id === Auth::id() ? ['tab' => 'conducted'] : []));
@endphp

<x-slot:header>
    @if(app()->environment('mobiledev'))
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
    $resultText = match ($record->result_zone) {
        'green' => 'Ошибок нет',
        'yellow', 'red' => $manager ? $this->zoneLabel() : 'Есть замечания',
        default => 'Без результата',
    };
    $summaryFields = ['Результат' => $resultText, 'Замечаний' => (int) $record->errors_count];
    if ($manager) {
        $summaryFields['Штрафные баллы'] = (int) $record->penalty_points;
    }
    $errors = $this->errors();
    $mediaItems = $record->mediaItems();
    $mediaByQuestion = collect($mediaItems)->keyBy(fn (array $item) => $item['room_index'].'-'.$item['question_index']);
    $roomSummary = $this->roomSummary($errors);

    $apartmentName = $record->apartment?->name ?? 'Квартира не указана';
    $resume = trim((string) ($record->comment ?? ''));
    $canReviewEvidence = Auth::id() === $record->supervisor_id || Auth::user()?->role === 'admin';
    $hasV2Evidence = $canReviewEvidence
        && \Illuminate\Support\Facades\Schema::hasTable('focus_v2_media_uploads')
        && \App\Models\FocusV2MediaUpload::query()
        ->where('control_response_id', $record->getKey())->exists();
    $evidenceProgress = $hasV2Evidence
        ? app(\App\Services\Controls\FocusV2MediaProgress::class)->forResponse($record, false)
        : null;
@endphp

<div x-data="controlMediaGallery" class="min-h-full bg-[#F5F5F5] px-5 pb-28 pt-[42px] text-[#171717]">
    <div class="mx-auto max-w-2xl space-y-6">
        <x-mobile.page-header title="Контроль" />
        <x-controls.detail-summary type="control" :employee="$record->cleaner?->name" :apartment="$apartmentName"
            :author="$record->supervisor?->name" :date="$record->inspection_date?->format('d.m.Y')"
            :tone="$tone" :fields="$summaryFields">
            @if($manager && filled($record->result_zone_reason))
                <p class="break-words text-[14px] leading-5">{{ $record->result_zone_reason }}</p>
            @endif
            @if($record->has_critical_failure)
                <p class="text-[14px] font-medium text-[#9F302B]">Критическая ошибка</p>
            @endif
        </x-controls.detail-summary>

                @if($hasV2Evidence)
                    <a href="{{ route('page-checks.control.focus-v2.review', $record) }}"
                        class="tris-mobile-card-press flex items-center justify-between gap-3 rounded-[24px] px-4 py-4 text-[14px] font-medium {{ $evidenceProgress['state'] === 'complete' ? 'bg-[#EAF7EF]' : 'bg-[#FFF4E5]' }}">
                        <span>
                            <span class="block font-bold">Фото и видео · {{ $evidenceProgress['state'] === 'complete' ? 'всё сохранено' : ($evidenceProgress['state'] === 'needs_review' ? 'нужна проверка' : 'догружаются') }}</span>
                            <span class="mt-1 block text-xs font-medium opacity-75">Прикреплено: {{ $evidenceProgress['attached'] }}, ожидается: {{ $evidenceProgress['pending'] + $evidenceProgress['ready_to_attach'] }}, отменено: {{ $evidenceProgress['cancelled'] }}</span>
                        </span>
                        <span class="text-xl" aria-hidden="true">›</span>
                    </a>
                @endif

                @if($resume !== '')
                    <x-controls.detail-section title="Резюме">
                        <p class="rounded-[24px] bg-white p-4 whitespace-pre-wrap break-words text-[14px] leading-6">{{ $resume }}</p>
                    </x-controls.detail-section>
                @endif

                @if($errors !== [] || $record->result_zone === 'green')
                    <x-controls.detail-section title="Замечания" :count="count($errors)">

                        @if(empty($errors))
                            <p class="rounded-[24px] bg-[#EAF7EF] p-4 text-[14px] font-medium text-[#1F7A45]">
                                Ошибок нет
                            </p>
                        @else
                            <div class="space-y-[12px]">
                                @foreach($errors as $error)
                                    @php
                                        $questionKey = $error['room_index'].'-'.$error['question_index'];
                                        $evidenceCount = count($mediaByQuestion->get($questionKey)['media'] ?? []);
                                        $corrective = is_array($error['corrective'] ?? null) ? $error['corrective'] : [];
                                    @endphp

                                    <div class="rounded-[24px] bg-white p-4">
                                        <div class="flex items-baseline justify-between gap-3">
                                            <h3 class="min-w-0 break-words text-[16px] font-semibold">{{ $error['room_title'] ?? 'Комната' }}</h3>
                                            @if($manager)<span class="shrink-0 text-[12px] text-[#777777]">−{{ (int) ($error['penalty_points'] ?? 0) }}</span>@endif
                                        </div>
                                        <div class="mt-3">
                                            @if(! empty($error['is_critical']))
                                                <p class="mb-2 text-[13px] font-medium text-[#C53B32]">Критическая ошибка</p>
                                            @endif

                                            <div class="text-[14px] leading-5 text-[#777777]">
                                                {{ $error['question'] ?? 'Вопрос' }}
                                            </div>

                                            <div class="mt-1 text-[15px] font-medium leading-5">
                                                {{ $error['selected_label'] ?? '—' }}
                                            </div>

                                            @if(filled($corrective['action'] ?? null) || ($corrective['repeats'] ?? null) !== null || ($corrective['recheck'] ?? null) !== null)
                                                <div class="mt-3 rounded-[14px] bg-[#FFF4E5] p-3 text-[14px] leading-5">
                                                    <div class="font-semibold">Корректирующие действия</div>
                                                    @if(filled($corrective['action'] ?? null))
                                                        <div class="mt-[4px]"><span class="font-semibold">Что сделать:</span> {{ $corrective['action'] }}</div>
                                                    @endif
                                                    @if(($corrective['repeats'] ?? null) !== null)
                                                        <div class="mt-[3px]">Ошибка повторяется: {{ $corrective['repeats'] ? 'да' : 'нет' }}</div>
                                                    @endif
                                                    @if(($corrective['recheck'] ?? null) !== null)
                                                        <div class="mt-[3px]">Повторный контроль: {{ $corrective['recheck'] ? 'нужен' : 'не нужен' }}</div>
                                                    @endif
                                                </div>
                                            @endif

                                            @if($evidenceCount > 0)
                                                <button type="button" data-finding-media="{{ $questionKey }}" x-on:click="openFinding($el)"
                                                    aria-haspopup="dialog" class="tris-mobile-press mt-3 inline-flex min-h-11 items-center gap-2 rounded-full bg-[#F5F5F5] px-4 text-sm font-medium">
                                                    <x-heroicon-o-paper-clip class="size-4" />
                                                    Фото и видео · {{ $evidenceCount }}
                                                    <span class="sr-only">— {{ $error['room_title'] }}, {{ $error['question'] }}</span>
                                                </button>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </x-controls.detail-section>
                @endif

                @if(! empty($roomSummary))
                    <x-controls.detail-section title="Комнаты">
                        <div class="divide-y divide-[#EAEAEA] rounded-[24px] bg-white px-4">
                            @foreach($roomSummary as $room)
                                <div class="flex items-center justify-between gap-3 py-3.5">
                                    <span class="min-w-0 break-words text-[14px] font-medium">{{ $room['title'] }}</span>
                                    @if($room['errors'] > 0)
                                        <span class="shrink-0 text-[13px] text-[#B76A16]">Замечаний: {{ $room['errors'] }}</span>
                                    @else
                                        <span class="shrink-0 text-[13px] text-[#1F7A45]">Без ошибок</span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </x-controls.detail-section>
                @endif

                @if($mediaItems !== [])
                    <x-controls.detail-section title="Фото и видео" :count="array_sum(array_map(fn ($item) => count($item['media']), $mediaItems))">
                        <div class="space-y-2">
                            @foreach($mediaItems as $item)
                                <details data-media-group="{{ $item['room_index'] }}-{{ $item['question_index'] }}"
                                    data-media-title="{{ $item['room'] }} · {{ $item['question'] }}"
                                    class="rounded-[24px] bg-white">
                                    <summary class="cursor-pointer px-4 py-4 text-[14px] font-medium">
                                        {{ $item['room'] }} · {{ $item['question'] }} <span class="font-normal text-[#596476]">({{ count($item['media']) }})</span>
                                    </summary>
                                    <div class="grid grid-cols-2 gap-2 px-3 pb-3 min-[420px]:grid-cols-3">
                                        @foreach($item['media'] as $file)
                                            @php
                                                $fileComment = trim((string) ($file['comment'] ?? ''));
                                                $isVideo = str_starts_with((string) ($file['mime'] ?? ''), 'video/');
                                            @endphp
                                            <figure class="min-w-0 overflow-hidden rounded-[14px] bg-white">
                                                <button
                                                    type="button"
                                                    data-control-media
                                                    data-url="{{ $file['url'] }}"
                                                    data-kind="{{ $isVideo ? 'video' : 'image' }}"
                                                    data-caption="{{ $fileComment }}"
                                                    x-on:click="open($el)"
                                                    aria-label="{{ $isVideo ? 'Открыть видео' : 'Открыть фото' }} {{ $loop->iteration }}: {{ $item['question'] }}"
                                                    class="tris-mobile-press block w-full overflow-hidden rounded-[14px] bg-[#F5F5F5] text-[#777777] focus-visible:outline-2 focus-visible:outline-[#285B86]"
                                                >
                                                    @if($isVideo)
                                                        <span class="grid aspect-[4/3] place-content-center justify-items-center gap-1 text-xs">
                                                            <x-heroicon-o-play-circle class="size-8" />Видео
                                                        </span>
                                                    @else
                                                        <img src="{{ $file['thumbnail_url'] }}" alt="" loading="lazy" decoding="async" class="aspect-[4/3] w-full object-cover">
                                                    @endif
                                                </button>
                                                @if($fileComment !== '')
                                                    <figcaption class="line-clamp-2 whitespace-pre-wrap break-words px-2 py-2 text-[13px] leading-[1.4] text-[#263238]">{{ $fileComment }}</figcaption>
                                                @endif
                                            </figure>
                                        @endforeach
                                    </div>
                                </details>
                            @endforeach
                        </div>

                        <x-mobile.media-viewer label="Фото и видео контроля" />
                    </x-controls.detail-section>
                @endif
    </div>
    @if(app()->environment('mobiledev'))
        <x-mobile.page-action-bar :back="$backUrl" />
    @endif
</div>
