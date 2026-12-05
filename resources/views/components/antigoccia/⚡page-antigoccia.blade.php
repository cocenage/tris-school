<?php

use App\Models\AntigocciaApplication;
use App\Models\AntigocciaReport;
use App\Models\Apartment;
use App\Services\Antigoccia\AntigocciaAssessment;
use App\Services\Antigoccia\AntigocciaCleaningStatistics;
use App\Services\Antigoccia\DeleteOwnAntigocciaReport;
use App\Services\Apartments\ApartmentAccessService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new class extends Component {
    use WithFileUploads, WithPagination;

    public string $apartmentId = '';
    public string $apartmentSearch = '';
    public string $cleaningDate = '';
    public string $submissionUuid = '';
    public array $answers = [];
    public array $photos = [];
    public bool $saved = false;
    public bool $showMyReports = false;
    public ?int $deleteCandidateId = null;
    public string $stage = 'setup';
    public string $activeSurface = 'mirrors';

    public function mount(): void
    {
        $this->newForm();
        $suggested = request()->query('apartment');
        if (ctype_digit((string) $suggested)
            && app(ApartmentAccessService::class)->visibleQuery(auth()->user())->whereKey((int) $suggested)->exists()) {
            $this->selectApartment((int) $suggested);
        }
    }

    public function newForm(): void
    {
        $this->cleaningDate = now('Europe/Rome')->toDateString();
        $this->stage = 'setup';
        $this->activeSurface = 'mirrors';
        $this->answers = AntigocciaAssessment::blankAnswers();
        $this->photos = [];
        $this->submissionUuid = (string) Str::uuid();
        $this->saved = false;
        $this->resetValidation();
    }

    public function selectApartment(int $id): void
    {
        $apartment = app(ApartmentAccessService::class)->visibleQuery(auth()->user())
            ->whereKey($id)->first();

        abort_unless($apartment, 403);

        $this->newForm();
        $this->apartmentId = (string) $id;
        $this->apartmentSearch = '';
    }

    public function clearApartment(): void
    {
        $this->apartmentId = '';
        $this->apartmentSearch = '';
        $this->newForm();
    }

    public function getApartmentMatchesProperty()
    {
        $search = mb_strtolower(trim($this->apartmentSearch));
        return app(ApartmentAccessService::class)->visibleQuery(auth()->user())
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search) {
                $query->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw("LOWER(COALESCE(address, '')) LIKE ?", ['%'.$search.'%']);
            }))
            ->orderBy('name')->get(['id', 'name', 'address']);
    }

    public function setDirt(string $surface, int $score): void
    {
        if (! array_key_exists($surface, AntigocciaAssessment::SURFACES) || ! in_array($score, [0, 1, 2], true)) {
            return;
        }

        $this->answers[$surface]['dirt'] = $score;
    }

    public function setRemoval(string $surface, string $value): void
    {
        if (! array_key_exists($surface, AntigocciaAssessment::SURFACES)
            || ! array_key_exists($value, AntigocciaAssessment::REMOVAL_OPTIONS)) {
            return;
        }

        $this->answers[$surface]['removal'] = $value;
    }

    public function getApartmentProperty()
    {
        if (! ctype_digit($this->apartmentId)) {
            return null;
        }

        return app(ApartmentAccessService::class)->visibleQuery(auth()->user())
            ->find((int) $this->apartmentId);
    }

    private function validCleaningDate(): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $this->cleaningDate, $date)
            && checkdate((int) $date[2], (int) $date[3], (int) $date[1]);
    }

    public function getApplicationProperty(): ?AntigocciaApplication
    {
        if (! $this->apartment || ! $this->validCleaningDate()) {
            return null;
        }
        return AntigocciaApplication::query()->where('apartment_id', $this->apartment->id)
            ->whereDate('applied_on', '<=', $this->cleaningDate)
            ->orderByDesc('applied_on')->orderByDesc('id')->first();
    }

    public function getPreviousCleaningDaysProperty(): ?int
    {
        if (! $this->apartment || ! $this->validCleaningDate()) {
            return null;
        }
        return app(AntigocciaCleaningStatistics::class)->daysSincePreviousRecordedCleaning(
            (int) $this->apartment->id, $this->cleaningDate
        );
    }

    public function startQuestions(): void
    {
        $this->resetValidation();
        try {
            $this->validate([
                'apartmentId' => ['required', 'integer'],
                'cleaningDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
            ]);
            abort_unless($this->apartment, 403);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            $this->dispatch('antigoccia-invalid', field: array_key_first($exception->errors()));
            return;
        }
        $this->stage = 'questions';
        $this->dispatch('antigoccia-scroll-top');
    }

    public function goSurface(string $surface): void
    {
        if (! array_key_exists($surface, AntigocciaAssessment::SURFACES) || $this->saved || $this->stage === 'setup') {
            return;
        }
        $this->activeSurface = $surface;
        $this->stage = 'questions';
        $this->dispatch('antigoccia-scroll-top');
    }

    public function returnToSetup(): void
    {
        if ($this->saved || ! in_array($this->stage, ['questions', 'review'], true)) {
            return;
        }

        $this->stage = 'setup';
        $this->dispatch('antigoccia-scroll-top');
    }

    public function previousStep(): void
    {
        if ($this->stage === 'review') {
            $this->stage = 'questions';
        } else {
            $keys = array_keys(AntigocciaAssessment::SURFACES);
            $index = array_search($this->activeSurface, $keys, true);
            if ($index !== false && $index > 0) {
                $this->activeSurface = $keys[$index - 1];
            } else {
                $this->stage = 'setup';
            }
        }
        $this->dispatch('antigoccia-scroll-top');
    }

    public function nextSurface(): void
    {
        if ($this->stage !== 'questions' || ! array_key_exists($this->activeSurface, AntigocciaAssessment::SURFACES)) {
            return;
        }
        $surface = $this->activeSurface;
        $answer = $this->answers[$surface] ?? [];
        $this->resetValidation();
        $messages = [];
        if (! in_array($answer['dirt'] ?? null, [0, 1, 2], true)) {
            $messages["answers.$surface.dirt"] = 'Выберите ответ.';
        }
        if (! array_key_exists($answer['removal'] ?? '', AntigocciaAssessment::REMOVAL_OPTIONS)) {
            $messages["answers.$surface.removal"] = 'Выберите ответ.';
        }
        if (! in_array($answer['remaining'] ?? null, ['yes', 'no'], true)) {
            $messages["answers.$surface.remaining"] = 'Выберите ответ.';
        }
        if (($answer['remaining'] ?? null) === 'yes' && ! isset($this->photos[$surface])) {
            $messages["photos.$surface"] = 'Добавьте фото загрязнений.';
        }
        if ($messages !== []) {
            foreach ($messages as $field => $message) {
                $this->addError($field, $message);
            }
            $this->dispatch('antigoccia-invalid', field: array_key_first($messages));
            return;
        }
        $keys = array_keys(AntigocciaAssessment::SURFACES);
        $index = array_search($surface, $keys, true);
        if (isset($keys[$index + 1])) {
            $this->goSurface($keys[$index + 1]);
            return;
        }
        foreach ($this->completion['items'] as $key => $state) {
            if (! $state['complete']) {
                $this->goSurface($key);
                return;
            }
        }
        $this->stage = 'review';
        $this->dispatch('antigoccia-scroll-top');
    }

    /**
     * Presentation-only state: answers stay independent and the assessment
     * service remains the authority for validation and required photos.
     */
    public function getCompletionProperty(): array
    {
        $items = [];
        $completed = 0;

        foreach (AntigocciaAssessment::SURFACES as $surface => $label) {
            $answer = $this->answers[$surface] ?? [];
            $dirt = $answer['dirt'] ?? null;
            $removal = $answer['removal'] ?? null;
            $remaining = $answer['remaining'] ?? null;

            $answered = (int) in_array($dirt, [0, 1, 2], true)
                + (int) (is_string($removal) && array_key_exists($removal, AntigocciaAssessment::REMOVAL_OPTIONS))
                + (int) in_array($remaining, ['yes', 'no'], true);

            $needsPhoto = $remaining === 'yes';
            $hasPhoto = isset($this->photos[$surface]) && $this->photos[$surface] !== null;
            $complete = $answered === 3 && (! $needsPhoto || $hasPhoto);

            if ($complete) {
                $completed++;
            }

            $items[$surface] = [
                'answered' => $answered,
                'complete' => $complete,
                'needs_photo' => $needsPhoto,
                'has_photo' => $hasPhoto,
                'label' => $needsPhoto && ! $hasPhoto && $answered === 3
                    ? 'Нужно фото'
                    : ($complete
                        ? ($needsPhoto ? 'Есть остатки' : 'Заполнено')
                        : ($answered > 0 ? 'В процессе' : 'Не начато')),
                'tone' => $needsPhoto && ($complete || $answered === 3)
                    ? 'danger'
                    : ($complete ? 'success' : ($answered > 0 ? 'progress' : 'idle')),
            ];
        }

        return [
            'completed' => $completed,
            'total' => count(AntigocciaAssessment::SURFACES),
            'items' => $items,
        ];
    }

    public function removePhoto(string $surface): void
    {
        if (! array_key_exists($surface, AntigocciaAssessment::SURFACES) || $this->saved) {
            return;
        }

        unset($this->photos[$surface]);
        $this->resetValidation('photos.'.$surface);
    }

    public function getMyReportsProperty()
    {
        return AntigocciaReport::query()
            ->with('apartment:id,name')
            ->where('user_id', auth()->id())
            ->latest('created_at')->latest('id')
            ->paginate(10, ['id', 'apartment_id', 'user_id', 'cleaning_date', 'created_at', 'remaining'], 'antigocciaMine');
    }

    public function requestDelete(int $id): void
    {
        abort_unless(auth()->check() && auth()->user()->isApproved() && auth()->user()->is_active, 403);
        abort_unless(AntigocciaReport::query()
            ->whereKey($id)->where('user_id', auth()->id())->exists(), 404);

        $this->deleteCandidateId = $id;
        $this->showMyReports = true;
    }

    public function cancelDelete(): void
    {
        $this->deleteCandidateId = null;
    }

    public function deleteMyReport(DeleteOwnAntigocciaReport $deletion): void
    {
        abort_unless(auth()->check(), 403);
        abort_unless($this->deleteCandidateId !== null, 400);

        $current = AntigocciaReport::query()
            ->whereKey($this->deleteCandidateId)
            ->where('user_id', auth()->id())
            ->firstOrFail();

        $wasCurrentSubmission = $current->submission_uuid === $this->submissionUuid;
        $deletion->delete(auth()->user(), (int) $this->deleteCandidateId);
        $this->deleteCandidateId = null;
        $this->resetPage('antigocciaMine');

        if ($wasCurrentSubmission) {
            $this->newForm();
        }

        $this->dispatch('toast', type: 'success', title: 'Ответ удалён');
    }

    public function submit(AntigocciaAssessment $assessment): void
    {
        $this->resetValidation();

        try {
            $this->persistAssessment($assessment);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());
            $keys = array_keys($exception->errors());
            $order = ['apartmentId', 'cleaningDate'];
            foreach (AntigocciaAssessment::SURFACES as $surface => $label) {
                array_push($order, "answers.$surface.dirt", "answers.$surface.removal", "answers.$surface.remaining", "photos.$surface");
            }
            $field = array_values(array_intersect($order, $keys))[0] ?? $keys[0] ?? 'apartmentId';
            $parts = explode('.', $field);
            if (in_array($parts[0], ['answers', 'photos'], true) && isset($parts[1]) && array_key_exists($parts[1], AntigocciaAssessment::SURFACES)) {
                $this->stage = 'questions';
                $this->activeSurface = $parts[1];
            } else {
                $this->stage = 'setup';
            }
            $this->dispatch('antigoccia-invalid', field: $field);
        }
    }

    private function persistAssessment(AntigocciaAssessment $assessment): void
    {
        abort_unless(auth()->user()?->isApproved() && auth()->user()?->is_active, 403);
        if ($this->saved) {
            return;
        }

        $this->validate([
            'apartmentId' => ['required', 'integer'],
            'cleaningDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
            'submissionUuid' => ['required', 'uuid'],
        ]);

        $apartment = $this->apartment;
        abort_unless($apartment, 403, 'Квартира недоступна.');
        $existing = AntigocciaReport::query()->where('submission_uuid', $this->submissionUuid)->first();
        if ($existing) {
            abort_unless($existing->user_id === auth()->id(), 403);
            $this->saved = true;

            return;
        }

        $answers = $assessment->validate($this->answers, $this->photos);
        $files = [];
        $uploadAttempt = (string) Str::uuid();

        try {
            foreach (AntigocciaAssessment::SURFACES as $surface => $label) {
                if ($this->photos[$surface] ?? null) {
                    $path = $this->photos[$surface]->store(
                        'antigoccia/'.$apartment->id.'/'.$this->submissionUuid.'/'.$uploadAttempt,
                        'local',
                    );
                    if (! $path) {
                        throw new \RuntimeException('Не удалось сохранить фотографию.');
                    }
                    $files[$surface] = $path;
                }
            }

            DB::transaction(function () use ($apartment, $answers, $files): void {
                Apartment::query()->whereKey($apartment->id)->lockForUpdate()->firstOrFail();
                AntigocciaReport::create([
                    'apartment_id' => $apartment->id,
                    'user_id' => auth()->id(),
                    'cleaner_name' => auth()->user()->name ?: auth()->user()->telegram_username ?: 'Не указано',
                    'cleaning_date' => $this->cleaningDate,
                    'days_since_previous_cleaning' => app(AntigocciaCleaningStatistics::class)
                        ->daysSincePreviousRecordedCleaning((int) $apartment->id, $this->cleaningDate),
                    'answers' => $answers,
                    'photos' => $files,
                    'remaining' => collect($answers)->contains(fn (array $answer): bool => $answer['remaining'] === 'yes'),
                    'submission_uuid' => $this->submissionUuid,
                ]);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete(array_values($files));
            throw $e;
        }

        $this->photos = [];
        $this->saved = true;
    }
};
?>
<x-slot:header><div class="hidden"></div></x-slot:header>

<div x-data="{
        uploading: false, progress: 0, uploadError: false,
        pickPhoto(event, surface) {
            const file = event.target.files?.[0];
            event.target.value = '';
            if (!file || this.uploading) return;
            this.uploadError = false;
            if (file.size > 10485760 || (file.type && !['image/jpeg','image/png','image/webp'].includes(file.type))) {
                this.uploadError = true;
                return;
            }
            this.uploading = true;
            this.progress = 0;
            this.$wire.upload('photos.' + surface, file,
                () => { this.uploading = false; this.progress = 100; },
                () => { this.uploading = false; this.uploadError = true; },
                (event) => { this.progress = event.detail.progress; },
                () => { this.uploading = false; }
            );
        }
    }"
    x-on:antigoccia-scroll-top.window="$el.closest('main')?.scrollTo({top: 0, behavior: 'instant'}); window.scrollTo({top: 0, behavior: 'instant'})"
    x-on:antigoccia-invalid.window="const field = $event.detail.field; const root = $el; $nextTick(() => requestAnimationFrame(() => { const el = Array.from(root.querySelectorAll('[data-antigoccia-field]')).find(node => node.dataset.antigocciaField === field); if (el) { el.scrollIntoView({behavior: 'smooth', block: 'center'}); (el.querySelector('button') || el).focus({preventScroll: true}); } }))" class="tris-request-form min-h-full w-full bg-[#F5F5F5] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
    <div class="mx-auto flex w-full max-w-2xl flex-col gap-4 px-5 pb-8 pt-[42px] sm:px-6">
        <header class="min-w-0">
            @if(in_array($stage, ['questions', 'review'], true) && !$saved)
                <button type="button" wire:click="returnToSetup" x-bind:disabled="uploading" wire:loading.attr="disabled"
                    class="inline-flex min-h-8 items-center gap-1 text-[15px] font-medium text-[#858585] active:text-[#2A1F1A] disabled:opacity-50"
                    aria-label="Антикапля — вернуться к исходным данным">
                    <span>Антикапля</span>
                    <x-heroicon-o-chevron-right class="size-4 shrink-0" />
                </button>
            @endif
            <h1 class="break-words text-[32px] font-semibold leading-tight tracking-[-0.045em]">{{ !$saved && $stage === 'questions' ? ($this->apartment?->name ?? 'Антикапля') : (!$saved && $stage === 'review' ? 'Сводка' : 'Антикапля') }}</h1>
            @if($stage === 'questions' && !$saved)
                <p class="mt-1 break-words text-[15px] leading-snug text-[#858585]">{{ auth()->user()->name ?: auth()->user()->telegram_username ?: 'Не указано' }}</p>
            @endif
        </header>
        @if($saved)
            <section role="status" class="flex items-start gap-4 rounded-2xl border border-emerald-200 bg-[#F0FAF4] p-4 text-emerald-900">
                <div class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-emerald-100">
                    <x-heroicon-o-check-circle class="size-7" />
                </div>
                <div class="min-w-0 flex-1">
                    <h2 class="text-[19px] font-bold">Анкета сохранена</h2>
                    <button type="button" wire:click="newForm" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-full bg-[#20386B] px-5 text-[14px] font-semibold text-white transition-colors hover:bg-[#2D5B95] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-800">
                        Новая анкета
                    </button>
                </div>
            </section>
        @endif

        <section x-show="$wire.stage === 'setup' && ! $wire.saved" class="rounded-[24px] bg-white p-1" aria-label="Данные уборки">
            @php
                $apartments = $this->apartmentMatches->map(fn ($apartment) => ['id'=>$apartment->id, 'name'=>$apartment->name, 'searchText'=>$apartment->address])->values()->all();
            @endphp
            <div wire:key="anti-focus-apartment" x-data="trisFocusField" data-antigoccia-field="apartmentId" data-focus-field="search" data-focus-action="selectApartment"
                data-focus-props="{{ json_encode(['id'=>'antigoccia-apartment','label'=>'Квартира','placeholder'=>'Выбрать квартиру','kind'=>'apartment','items'=>$apartments,'modelValue'=>$apartmentId,'error'=>$errors->first('apartmentId')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                <div wire:ignore data-focus-field-mount></div>
            </div>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="grid grid-cols-2 divide-x divide-[#EEEEEE]">
                <div class="flex min-h-[72px] min-w-0 flex-col justify-center gap-1 px-3 py-3">
                    <span class="text-[12px] leading-5 text-[#777]">Обработка</span>
                    <span class="break-words text-[15px] font-medium tabular-nums">{{ $this->application?->applied_on?->format('d.m.Y') ?? 'Нет данных' }}</span>
                </div>
                <div wire:key="anti-focus-date" x-data="trisFocusField" data-antigoccia-field="cleaningDate" data-focus-field="date" data-focus-action="cleaningDate"
                    data-focus-props="{{ json_encode(['id'=>'antigoccia-date','label'=>'Уборка','modelValue'=>$cleaningDate,'maxDate'=>now('Europe/Rome')->toDateString(),'error'=>$errors->first('cleaningDate')], JSON_INVALID_UTF8_SUBSTITUTE) }}">
                    <div wire:ignore data-focus-field-mount></div>
                </div>
            </div>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="px-3 py-3">
                <span class="block text-[12px] leading-5 text-[#777]">Дней с прошлой уборки</span>
                <span class="block text-[15px] font-medium">{{ $this->previousCleaningDays === null ? 'Нет данных' : $this->previousCleaningDays.' дн.' }}</span>
            </div>
        </section>

        @unless($saved)
            @php
                $completion = $this->completion;
            @endphp
            <nav x-show="$wire.stage === 'questions'" class="sticky top-0 z-20 -mx-5 flex gap-1.5 overflow-x-auto bg-[#F5F5F5] px-5 pb-3 pt-2 [scrollbar-width:none]" aria-label="Проверка поверхностей" data-no-page-swipe>
                @foreach(AntigocciaAssessment::SURFACES as $key => $surfaceLabel)
                    <button type="button" wire:click="goSurface('{{ $key }}')" x-bind:disabled="uploading" class="flex min-h-10 shrink-0 items-center gap-2 whitespace-nowrap rounded-full px-3.5 py-2 text-[14px] font-medium {{ $activeSurface === $key ? 'bg-[#2A1F1A] text-white' : 'bg-white text-[#2A1F1A]' }}" aria-current="{{ $activeSurface === $key ? 'step' : 'false' }}">
                        {{ ['mirrors' => 'Зеркала', 'shower_outside' => 'Стекло снаружи', 'shower_inside' => 'Стекло внутри', 'shower_walls' => 'Стены'][$key] }}
                        <span class="text-[12px] opacity-60">{{ 3 - $completion['items'][$key]['answered'] + (int) ($completion['items'][$key]['needs_photo'] && ! $completion['items'][$key]['has_photo']) }}</span>
                    </button>
                @endforeach
            </nav>
            <form id="antigoccia-form" wire:submit="submit" class="space-y-4" x-show="$wire.stage !== 'setup'">
                @foreach(\App\Services\Antigoccia\AntigocciaAssessment::SURFACES as $surface => $label)
                    @php
                        $dirt = $answers[$surface]['dirt'] ?? null;
                        $removal = $answers[$surface]['removal'] ?? null;
                        $remaining = $answers[$surface]['remaining'] ?? '';
                        $state = $completion['items'][$surface];
                        $stateStyle = match ($state['tone']) {
                            'success' => 'bg-emerald-50 text-emerald-700 ring-emerald-100',
                            'danger' => 'bg-red-50 text-red-700 ring-red-100',
                            'progress' => 'bg-blue-50 text-[#2865A3] ring-blue-100',
                            default => 'bg-[#F3F5F8] text-[#7A8799] ring-[#E9EDF2]',
                        };
                    @endphp
                    <section wire:key="antigoccia-{{ $surface }}" x-show="$wire.stage === 'questions' && $wire.activeSurface === '{{ $surface }}'" class="space-y-3">
                        <h2 class="text-[20px] font-semibold leading-tight tracking-[-0.02em]">{{ Str::ucfirst(mb_strtolower($label)) }}</h2>
                        <span class="sr-only" role="status">{{ $state['label'] }}</span>
                        <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-3.5 py-1">
                            <fieldset tabindex="-1" data-antigoccia-field="answers.{{ $surface }}.dirt" class="min-w-0 scroll-mt-24 py-3 focus:outline-none">
                                <legend class="float-left w-full px-1 text-[16px] font-semibold leading-[1.4]">Загрязнение до уборки</legend>
                                <div class="clear-both grid gap-1 pt-3">
                                    @foreach([0 => ['Не видно', 'bg-[#DDEFE2]'], 1 => ['Лёгкое', 'bg-[#F5E7CA]'], 2 => ['Сильное', 'bg-[#F5E7CA]']] as $score => [$answerLabel, $tone])
                                        @php
                                            $chosen = (string) $dirt === (string) $score;
                                        @endphp
                                        <button type="button" wire:click="setDirt('{{ $surface }}', {{ $score }})" aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                                            class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-left text-[15px] font-medium leading-[1.4] {{ $chosen ? $tone : 'bg-transparent' }}">
                                            <span class="min-w-0 flex-1 break-words">{{ $answerLabel }}</span>
                                            @if($chosen)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                        </button>
                                    @endforeach
                                </div>
                                @error('answers.'.$surface.'.dirt')<p role="alert" class="mt-2 px-1 text-[13px] font-medium text-[#C53B32]">{{ $message }}</p>@enderror
                            </fieldset>

                            <fieldset tabindex="-1" data-antigoccia-field="answers.{{ $surface }}.removal" class="min-w-0 scroll-mt-24 py-3 focus:outline-none">
                                <legend class="float-left w-full px-1 text-[16px] font-semibold leading-[1.4]">Удаление загрязнений</legend>
                                <div class="clear-both grid gap-1 pt-3">
                                    @foreach(AntigocciaAssessment::REMOVAL_OPTIONS as $value => $option)
                                        @php
                                            $chosen = $removal === $value;
                                        @endphp
                                        <button type="button" wire:click="setRemoval('{{ $surface }}', '{{ $value }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                                            class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-left text-[15px] font-medium leading-[1.4] {{ $chosen ? (in_array($value, ['medium','hard'], true) ? 'bg-[#F5E7CA]' : ($value === 'easy' ? 'bg-[#DDEFE2]' : 'bg-[#E4E4E4]')) : 'bg-transparent' }}">
                                            <span class="min-w-0 flex-1 break-words">{{ $option['label'] }}<span class="mt-1 block text-[12px] font-normal text-[#777]">{{ $option['description'] }}</span></span>
                                            @if($chosen)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                        </button>
                                    @endforeach
                                </div>
                                @error('answers.'.$surface.'.removal')<p role="alert" class="mt-2 px-1 text-[13px] font-medium text-[#C53B32]">{{ $message }}</p>@enderror
                            </fieldset>

                            <fieldset tabindex="-1" data-antigoccia-field="answers.{{ $surface }}.remaining" class="min-w-0 scroll-mt-24 py-3 focus:outline-none">
                                <legend class="float-left w-full px-1 text-[16px] font-semibold leading-[1.4]">Остались загрязнения?</legend>
                                <div class="clear-both grid gap-1 pt-3">
                                    @foreach(['no' => ['Нет, чисто','bg-[#DDEFE2]'], 'yes' => ['Да, остались','bg-[#F5E7CA]']] as $value => [$answerLabel, $tone])
                                        <label class="relative flex min-h-12 cursor-pointer items-center gap-3 rounded-[15px] px-2.5 py-3 text-[15px] font-medium leading-[1.4] {{ $remaining === $value ? $tone : 'bg-transparent' }}">
                                            <input type="radio" wire:model.live="answers.{{ $surface }}.remaining" name="remaining-{{ $surface }}" value="{{ $value }}" class="sr-only">
                                            <span class="min-w-0 flex-1">{{ $answerLabel }}</span>
                                            @if($remaining === $value)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                        </label>
                                    @endforeach
                                </div>
                                @error('answers.'.$surface.'.remaining')<p role="alert" class="mt-2 px-1 text-[13px] font-medium text-[#C53B32]">{{ $message }}</p>@enderror
                            </fieldset>

                            <div tabindex="-1" data-antigoccia-field="photos.{{ $surface }}" class="scroll-mt-24 py-3 focus:outline-none">
                                @if($state['has_photo'])
                                    <div class="mb-2 grid grid-cols-3 gap-1.5">
                                        <div class="relative aspect-square overflow-hidden rounded-[12px] bg-[#EAEAEA]">
                                            <img src="{{ $photos[$surface]->temporaryUrl() }}" alt="Фото поверхности {{ $label }}" class="size-full object-cover">
                                            <button type="button" wire:click="removePhoto('{{ $surface }}')" aria-label="Удалить фото" class="absolute right-1.5 top-1.5 grid size-8 place-items-center rounded-full bg-black/45 text-white"><x-heroicon-o-x-mark class="size-4" /></button>
                                        </div>
                                    </div>
                                @endif
                                <div class="flex items-center justify-between gap-2 px-1">
                                    <div>
                                        <p class="text-[15px] font-medium">Фото поверхности</p>
                                        <p class="text-[12px] {{ $state['needs_photo'] && !$state['has_photo'] ? 'text-[#C53B32]' : 'text-[#777]' }}">{{ $state['needs_photo'] ? 'Обязательно' : 'Необязательно' }}</p>
                                    </div>
                                    <button type="button" class="grid size-11 shrink-0 place-items-center rounded-full bg-transparent disabled:opacity-40" aria-label="{{ $state['has_photo'] ? 'Заменить фотографию' : 'Добавить фотографию' }}" x-bind:disabled="uploading" x-on:click="document.getElementById('photo-{{ $surface }}').click()">
                                        <svg class="size-6" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="2.5" y="3.5" width="19" height="17" rx="4" fill="#B5B5B5"/><circle cx="15.7" cy="8.5" r="2" fill="#222"/><path d="m3.7 16 4.7-5a1.8 1.8 0 0 1 2.6 0l3.6 3.8 1.7-1.6a1.7 1.7 0 0 1 2.3 0l1.7 1.7v2.6a2.8 2.8 0 0 1-2.8 2.8H6.5a2.8 2.8 0 0 1-2.8-2.8V16Z" fill="#222"/></svg>
                                        </button>
                                    <input id="photo-{{ $surface }}" type="file" multiple accept="application/x-tris-gallery-1,image/jpeg,image/png,image/webp" wire:key="antigoccia-photo-input-{{ $surface }}"
                                        x-on:change="pickPhoto($event, '{{ $surface }}')" aria-label="Фото поверхности {{ $label }}" x-bind:disabled="uploading" class="sr-only">
                                </div>
                                <div x-show="uploading" x-cloak role="status" class="mt-2 px-1">
                                    <div class="flex items-center justify-between text-[12px] text-[#777]"><span>Фото</span><span class="tabular-nums" x-text="progress + '%'"></span></div>
                                    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-[#EEEEEE]"><div class="h-full rounded-full bg-[#78B3F5]" x-bind:style="'width:' + progress + '%'"></div></div>
                                </div>
                                <p x-show="uploadError" x-cloak class="mt-2 px-1 text-[13px] text-[#C53B32]">Фото не загрузилось. Выберите его ещё раз.</p>
                                @error('photos.'.$surface)<p role="alert" class="mt-2 px-1 text-[13px] text-[#C53B32]">{{ $message }}</p>@enderror
                            </div>
                        </div>
                    </section>
                @endforeach

                <section x-show="$wire.stage === 'review'" class="space-y-3">
                    <div class="rounded-[24px] bg-white p-4">
                        <h2 class="mb-3 text-[20px] font-semibold">Данные уборки</h2>
                        <p class="text-[15px] font-medium">{{ $this->apartment?->name }}</p>
                        <p class="mt-1 text-sm text-[#777]">Уборка: {{ $cleaningDate }}</p>
                        <p class="mt-1 text-sm text-[#777]">Обработка: {{ $this->application?->applied_on?->format('d.m.Y') ?? 'Нет данных' }}</p>
                    </div>
                    <div class="rounded-[24px] bg-white p-4" role="progressbar" aria-valuenow="{{ $completion['completed'] }}" aria-valuemin="0" aria-valuemax="{{ $completion['total'] }}" aria-label="Заполнено поверхностей">
                        @foreach(AntigocciaAssessment::SURFACES as $key => $surfaceLabel)
                            <button type="button" wire:click="goSurface('{{ $key }}')" class="flex min-h-14 w-full items-center justify-between gap-3 border-b border-[#EEEEEE] text-left last:border-0">
                                <span class="text-[15px] font-medium">{{ Str::ucfirst(mb_strtolower($surfaceLabel)) }}</span>
                                <span class="shrink-0 text-xs {{ $completion['items'][$key]['complete'] ? 'text-emerald-700' : 'text-[#C53B32]' }}">{{ $completion['items'][$key]['label'] }}</span>
                            </button>
                        @endforeach
                    </div>
                </section>
            </form>
            <div class="tris-page-actions tris-shift-actions" data-tris-page-actions>
                <div class="tris-page-actions-inner">
                    @if($stage === 'setup')
                        <a href="{{ ($returnApartment = \App\Services\Apartments\ApartmentReturn::resolve(request()->query('fromApartment'))) ? route('page-apartments.show', $returnApartment) : route('page-checks') }}" data-tris-restore-scroll class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></a>
                    @else
                        <button type="button" wire:click="previousStep" x-bind:disabled="uploading" class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></button>
                    @endif
                    <div class="tris-page-actions-content">
                        @if($stage === 'setup')
                            <button type="button" wire:click="startQuestions" class="tris-action-primary" @if(!$apartmentId) style="background:#E4E4E4;color:#777" @endif>Далее</button>
                        @elseif($stage === 'questions')
                            <button type="button" wire:click="nextSurface" x-bind:disabled="uploading" wire:loading.attr="disabled" class="tris-action-primary">Далее</button>
                        @else
                            <button type="submit" form="antigoccia-form" x-bind:disabled="uploading" wire:loading.attr="disabled" wire:target="submit" class="tris-action-primary">
                                <span wire:loading.remove wire:target="submit">Завершить</span><span wire:loading wire:target="submit">Сохранение…</span>
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        @endunless

    </div>
</div>
