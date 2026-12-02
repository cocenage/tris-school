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
    $backUrl = $fromChecks ? route('page-checks', array_filter(\Illuminate\Support\Arr::only((array) request()->query('list', []), ['search','type','zone','dateFrom','dateTo','apartment','author','employee','employeeId','apartmentId','checkerId','fillerId','completed','page','fromApartment','fromProfile']), 'is_string')) : ($canReturnToAll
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
    $resultBackground = match ($record->result_zone) {
        'green' => 'green',
        'yellow', 'red' => 'yellow',
        default => 'neutral',
    };
    $errors = $this->errors();
    $mediaItems = $record->mediaItems();
    $mediaByQuestion = collect($mediaItems)->keyBy(fn (array $item) => $item['room_index'].'-'.$item['question_index']);
    $errorsByQuestion = collect($errors)->keyBy(fn (array $error) => $error['room_index'].'-'.$error['question_index']);
    $errorsByRoom = collect($errors)->groupBy('room_index');
    $schema = is_array($record->schema_snapshot) ? $record->schema_snapshot : [];
    $responses = is_array($record->responses) ? $record->responses : [];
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
    $canReviewEvidence = Auth::id() === $record->supervisor_id || Auth::user()?->role === 'admin';
    $hasV2Evidence = $canReviewEvidence
        && \Illuminate\Support\Facades\Schema::hasTable('focus_v2_media_uploads')
        && \App\Models\FocusV2MediaUpload::query()
        ->where('control_response_id', $record->getKey())->exists();
    $evidenceProgress = $hasV2Evidence
        ? app(\App\Services\Controls\FocusV2MediaProgress::class)->forResponse($record, false)
        : null;
@endphp

<div x-data="controlMediaGallery" data-result-background="{{ $resultBackground }}" @class(['tris-check-result min-h-full px-5 pb-8 pt-[42px] text-[#171717]', 'bg-[#EAF7EF]' => $resultBackground === 'green', 'bg-[#FFF4E5]' => $resultBackground === 'yellow', 'bg-white' => $resultBackground === 'neutral'])>
    <div class="mx-auto max-w-2xl space-y-6">
        <x-controls.detail-header type="control" title="Контроль"
            :date="($record->inspection_date ?? $record->cleaning_date ?? $record->created_at)?->format('d.m.Y')"
            :employee="$record->cleaner" :apartment="$apartmentName" :author="$record->supervisor" />

        <section class="space-y-3">
            <h2 class="text-[26px] font-semibold leading-8 tracking-[-0.035em] {{ $resultColor }}">{{ $resultText }}</h2>
            <p class="whitespace-pre-wrap break-words text-[15px] leading-6 {{ $resume === '' ? 'text-[#777777]' : 'text-[#444444]' }}">{{ $resume !== '' ? $resume : 'Резюме не добавлено' }}</p>
        </section>

        @if($errors !== [])
            <section aria-label="Ошибки">
                <div class="space-y-5">
                    @foreach($errorsByRoom as $roomErrors)
                        <section class="space-y-3 border-b border-black/10 pb-5 last:border-0 last:pb-0">
                            <h3 class="text-[14px] font-medium text-[#777777]">{{ $roomErrors->first()['room_title'] ?? 'Комната' }}</h3>
                            @foreach($roomErrors as $error)
                                @php
                                    $key = $error['room_index'].'-'.$error['question_index'];
                                    $item = $mediaByQuestion->get($key);
                                    $corrective = is_array($error['corrective'] ?? null) ? $error['corrective'] : [];
                                @endphp
                                <div class="space-y-2.5 {{ $loop->first ? '' : 'pt-3' }}">
                                    <div>
                                        <p class="break-words text-[15px] font-semibold leading-5">{{ $error['question'] ?? 'Вопрос' }}</p>
                                        @if(filled($error['selected_label'] ?? null) && $error['selected_label'] !== '—')
                                            <p class="mt-1 break-words text-[14px] leading-5 {{ $resultColor }}">{{ $error['selected_label'] }}</p>
                                        @endif
                                        @if(!empty($error['is_critical']))
                                            <p class="mt-1 text-[12px] font-medium {{ $manager ? 'text-[#C53B32]' : 'text-[#9C5B12]' }}">Критическая ошибка</p>
                                        @endif
                                    </div>
                                    @if($item)
                                        <x-controls.detail-media :item="$item" />
                                    @endif
                                    @if(filled($corrective['action'] ?? null))
                                        <p class="whitespace-pre-wrap break-words text-[14px] leading-5 text-[#555555]">{{ $corrective['action'] }}</p>
                                    @endif
                                    @if(($corrective['repeats'] ?? null) === true || ($corrective['recheck'] ?? null) === true)
                                        <p class="text-[13px] leading-5 text-[#777777]">
                                            @if($corrective['repeats'] ?? false)Повторная ошибка.@endif
                                            @if($corrective['recheck'] ?? false) Нужен повторный контроль.@endif
                                        </p>
                                    @endif
                                </div>
                            @endforeach
                        </section>
                    @endforeach
                </div>
            </section>
        @elseif($errorCount > 0)
            <p class="text-[14px] text-[#777777]">Подробности ошибок в этой записи не сохранились.</p>
        @endif

        @if($hasV2Evidence && $evidenceProgress['state'] !== 'complete')
            <a href="{{ route('page-checks.control.focus-v2.review', $record) }}" class="tris-mobile-press flex items-center justify-between gap-3 border-y border-[#E5E5E5] py-3 text-[14px]">
                <span>
                    <span class="block font-medium">{{ $evidenceProgress['state'] === 'needs_review' ? 'Вложения требуют проверки' : 'Фото и видео догружаются' }}</span>
                    <span class="mt-1 block text-xs text-[#777777]">Прикреплено: {{ $evidenceProgress['attached'] }}, ожидается: {{ $evidenceProgress['pending'] + $evidenceProgress['ready_to_attach'] }}, отменено: {{ $evidenceProgress['cancelled'] }}</span>
                </span>
                <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#777777]" />
            </a>
        @endif

        <details class="group border-t border-black/10">
            <summary class="tris-mobile-press flex min-h-14 cursor-pointer list-none items-center gap-3 py-3 text-[20px] font-semibold leading-6 tracking-[-0.025em] text-[#2A1F1A] [&::-webkit-details-marker]:hidden">
                <span class="flex-1">Все ответы</span>
                <x-heroicon-o-chevron-down class="size-4 shrink-0 text-[#777777] transition-transform group-open:rotate-180" />
            </summary>
            @if($manager)
                <div class="space-y-1 pb-4 text-[13px] leading-5 text-[#777777]">
                    <p>{{ $this->zoneLabel() }} · Штрафные баллы: {{ (int) $record->penalty_points }}</p>
                    @if(filled($record->result_zone_reason))<p class="break-words">{{ $record->result_zone_reason }}</p>@endif
                    @if($record->has_critical_failure)<p class="text-[#C53B32]">Критическая ошибка</p>@endif
                </div>
            @endif
            @forelse($schema as $roomIndex => $room)
                @continue(!is_array($room))
                <section class="space-y-4 border-t border-black/10 py-4">
                    <h3 class="text-[14px] font-medium text-[#777777]">{{ $room['title'] ?? 'Комната' }}</h3>
                    @foreach((array) ($room['items'] ?? []) as $questionIndex => $question)
                        @continue(!is_array($question))
                        @php
                            $key = $roomIndex.'-'.$questionIndex;
                            $answer = data_get($responses, "{$roomIndex}.{$questionIndex}", []);
                            $answer = is_array($answer) ? $answer : [];
                            $answerLabel = ControlResponse::resolveAnswerText($question, trim((string) ($answer['selected'] ?? '')), trim((string) ($answer['custom'] ?? '')));
                            $finding = $errorsByQuestion->get($key);
                            $item = $mediaByQuestion->get($key);
                            $corrective = is_array($answer['corrective'] ?? null) ? $answer['corrective'] : [];
                        @endphp
                        <div class="space-y-1.5">
                            <div class="flex items-start gap-2">
                                <p class="min-w-0 flex-1 break-words text-[15px] font-semibold leading-5">{{ $question['question'] ?? 'Вопрос' }}</p>
                                @if($finding)<x-heroicon-o-exclamation-circle class="size-4 shrink-0 text-[#B76A16]" />@endif
                            </div>
                            <p class="break-words text-[14px] leading-5 {{ $finding ? $resultColor : 'text-[#777777]' }}">{{ $answerLabel }}</p>
                            @if($manager && $finding)<p class="text-xs text-[#777777]">Штраф: {{ (int) ($finding['penalty_points'] ?? 0) }}</p>@endif
                            @if(filled($corrective['action'] ?? null))<p class="whitespace-pre-wrap break-words text-[13px] text-[#555555]">{{ $corrective['action'] }}</p>@endif
                            @if(($corrective['repeats'] ?? null) !== null)<p class="text-xs text-[#777777]">Ошибка повторяется: {{ $corrective['repeats'] ? 'да' : 'нет' }}</p>@endif
                            @if(($corrective['recheck'] ?? null) !== null)<p class="text-xs text-[#777777]">Повторный контроль: {{ $corrective['recheck'] ? 'нужен' : 'не нужен' }}</p>@endif
                            @if($item && !$finding)
                                <x-controls.detail-media :item="$item" />
                            @elseif($item)
                                <button type="button" data-finding-media="{{ $key }}" x-on:click="openFinding($el)" class="text-[13px] font-medium text-[#555555] underline underline-offset-2">Фото и видео</button>
                            @endif
                        </div>
                    @endforeach
                </section>
            @empty
                <p class="py-3 text-[14px] text-[#777777]">Ответы не сохранились.</p>
            @endforelse
            @if($hasV2Evidence && $evidenceProgress['state'] === 'complete')
                <a href="{{ route('page-checks.control.focus-v2.review', $record) }}" class="flex items-center justify-between gap-3 border-t border-[#E5E5E5] py-3 text-[14px]">Фото и видео · всё сохранено <x-heroicon-o-chevron-right class="size-4 text-[#777777]" /></a>
            @endif
        </details>

        @if($linkedCoachings->isNotEmpty() || $canCreateCoaching)
            <x-controls.detail-section title="Коучинг" class="border-t border-black/10 pt-5">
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
                @if($canCreateCoaching)
                    <a href="{{ route('page-coachings.create', ['control_response' => $record->id]) }}" wire:navigate class="tris-mobile-press flex min-h-11 items-center justify-center rounded-full bg-[#2A1F1A] px-4 text-[14px] font-medium text-white">Провести коучинг</a>
                @endif
            </x-controls.detail-section>
        @endif

        @if($mediaItems !== [])
            <x-mobile.media-viewer label="Фото и видео контроля" />
        @endif
    </div>
    @if(app()->environment('mobiledev'))
        <x-mobile.page-action-bar :back="$backUrl" />
    @endif
</div>
