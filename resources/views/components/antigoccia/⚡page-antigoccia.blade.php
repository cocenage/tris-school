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
            ->orderBy('name')->limit(20)->get(['id', 'name', 'address']);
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
<div x-data="{ picker: false, openPicker() { this.picker = true; this.$nextTick(() => this.$refs.apartmentSearch?.focus()); } }"
    x-on:antigoccia-scroll-top.window="$el.scrollTo({top: 0, behavior: 'instant'}); window.scrollTo({top: 0, behavior: 'instant'})"
    x-on:antigoccia-invalid.window="const field = $event.detail.field; const root = $el; $nextTick(() => requestAnimationFrame(() => { const el = Array.from(root.querySelectorAll('[data-antigoccia-field]')).find(node => node.dataset.antigocciaField === field); if (el) { el.scrollIntoView({behavior: 'smooth', block: 'center'}); el.focus({preventScroll: true}); } }))" class="h-full min-h-0 w-full overflow-y-auto bg-[#F5F5F5] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
    <main class="mx-auto flex w-full max-w-2xl flex-col gap-4 px-5 pb-[calc(112px+env(safe-area-inset-bottom))] pt-[42px] sm:px-6">
        <header>
            <h1 class="text-[32px] font-semibold leading-tight tracking-[-0.045em]">{{ $stage === 'review' && ! $saved ? 'Сводка' : 'Антикапля' }}</h1>
            @if($stage !== 'setup' && ! $saved)<p class="mt-1 text-[14px] text-[#777]">{{ $this->apartment?->name }}</p>@endif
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
            <button type="button" @click="openPicker()" tabindex="0" data-antigoccia-field="apartmentId" class="flex min-h-[80px] w-full items-center gap-3 rounded-[18px] px-3 py-3 text-left @error('apartmentId') bg-[#FFF1F0] ring-2 ring-inset ring-[#C53B32] @enderror">
                <span class="grid size-12 shrink-0 place-items-center rounded-[16px] bg-[#F5F5F5] text-[#777]"><x-heroicon-o-home class="size-6" /></span>
                <span class="min-w-0 flex-1"><span class="block text-[12px] leading-5 text-[#777]">Квартира</span><span class="block break-words text-[15px] font-medium {{ $this->apartment ? 'text-[#2A1F1A]' : 'text-[#777]' }}">{{ $this->apartment?->name ?? 'Выбрать квартиру' }}</span>
                    @error('apartmentId')<span role="alert" class="block text-xs text-[#C53B32]">{{ $message }}</span>@enderror
                </span>
                <x-heroicon-o-chevron-right class="size-[18px] text-[#999]" />
            </button>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="grid grid-cols-2 divide-x divide-[#EEEEEE]">
                <div class="min-w-0 px-3 py-3">
                    <span class="block text-[12px] leading-5 text-[#777]">Обработка</span>
                    <span class="block text-[15px] font-medium">{{ $this->application?->applied_on?->format('d.m.Y') ?? 'Не зарегистрирована' }}</span>
                </div>
                <div class="min-w-0 rounded-[18px] px-3 py-3 @error('cleaningDate') bg-[#FFF1F0] ring-2 ring-inset ring-[#C53B32] @enderror">
                    <label for="antigoccia-date" class="block text-[12px] leading-5 text-[#777]">Уборка</label>
                    <input id="antigoccia-date" data-antigoccia-field="cleaningDate" type="date" wire:model.live="cleaningDate" max="{{ now('Europe/Rome')->toDateString() }}" class="min-h-8 w-full min-w-0 border-0 bg-transparent p-0 text-[15px] font-medium focus:ring-0">
                    @error('cleaningDate')<p role="alert" class="text-xs text-[#C53B32]">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="mx-3 h-px bg-[#EEEEEE]"></div>
            <div class="px-3 py-3">
                <span class="block text-[12px] leading-5 text-[#777]">Дней с прошлой уборки</span>
                <span class="block text-[15px] font-medium">{{ $this->previousCleaningDays === null ? 'Нет данных' : $this->previousCleaningDays.' дн.' }}</span>
            </div>
        </section>

        <template x-teleport="body">
            <div x-cloak x-show="picker" @keydown.escape.window="picker = false" role="dialog" aria-modal="true" aria-label="Выбор квартиры" class="fixed inset-0 z-[1000] mx-auto flex max-w-[768px] flex-col bg-white text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]">
                <div class="px-5 pb-3 pt-[max(42px,calc(env(safe-area-inset-top)+10px))]">
                    <div class="flex min-h-12 items-center gap-2 rounded-full bg-[#F5F5F5] px-4">
                        <x-heroicon-o-magnifying-glass class="size-5 text-[#777]" />
                        <input x-ref="apartmentSearch" id="antigoccia-apartment-search" type="search" wire:model.live.debounce.250ms="apartmentSearch" placeholder="Поиск" autocomplete="off" class="min-w-0 flex-1 border-0 bg-transparent py-3 text-base focus:ring-0">
                        <button type="button" @click="$wire.set('apartmentSearch', ''); $refs.apartmentSearch.focus()" class="grid size-8 place-items-center rounded-full bg-[#E4E4E4] text-[#777]" aria-label="Очистить"><x-heroicon-o-x-mark class="size-4" /></button>
                    </div>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto px-5 pb-24" role="listbox">
                    @forelse($this->apartmentMatches as $option)
                        <button type="button" role="option" aria-selected="{{ (int) $apartmentId === (int) $option->id ? 'true' : 'false' }}" wire:key="antigoccia-apartment-option-{{ $option->id }}" @click="picker = false; $wire.selectApartment({{ $option->id }})" class="flex min-h-16 w-full items-center gap-3 rounded-[18px] px-3 py-2 text-left">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-[#F5F5F5] text-[#777]"><x-heroicon-o-home class="size-5" /></span>
                            <span class="min-w-0 flex-1 text-[15px] font-medium">{{ $option->name }}@if($option->address)<span class="block text-xs text-[#777]">{{ $option->address }}</span>@endif</span>
                            @if((int) $apartmentId === (int) $option->id)<x-heroicon-o-check class="size-5" />@endif
                        </button>
                    @empty
                        <p class="py-12 text-center text-sm text-[#777]">Ничего не найдено</p>
                    @endforelse
                </div>
                <div class="absolute inset-x-0 bottom-[max(12px,env(safe-area-inset-bottom))] flex justify-center">
                    <button type="button" @click="picker = false" class="grid h-[50px] w-[56px] place-items-center rounded-full bg-[#F5F5F5]" aria-label="Закрыть"><x-heroicon-o-x-mark class="size-6" /></button>
                </div>
            </div>
        </template>

        @unless($saved)
                                <button type="button" wire:click="clearApartment" class="min-h-10 shrink-0 rounded-full bg-white px-3 text-[12px] font-bold text-[#20386B] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#20386B]">Изменить</button>
                            @endunless
                        </div>
                    @else
                        <div class="relative">
                            <x-heroicon-o-magnifying-glass class="pointer-events-none absolute left-4 top-3.5 size-5 text-[#8795A8]" />
                            <input id="antigoccia-apartment-search" type="search" wire:model.live.debounce.250ms="apartmentSearch"
                                placeholder="Название квартиры или адрес" autocomplete="off"
                                role="combobox" aria-autocomplete="list" aria-controls="antigoccia-apartment-options" aria-expanded="true" class="min-h-[52px] w-full rounded-xl border border-[#E0E6ED] bg-[#F7F9FB] py-3 pl-11 pr-4 text-[14px] text-[#1D2C47] outline-none placeholder:text-[#8A96A8] focus:border-[#3181BB] focus:ring-2 focus:ring-[#3181BB]/20">
                        </div>
                        <div id="antigoccia-apartment-options" role="listbox" class="mt-2 max-h-[230px] space-y-1 overflow-y-auto rounded-xl border border-[#E8EDF3] p-1.5">
                            <p wire:loading wire:target="apartmentSearch" class="px-3 py-2 text-[12px] text-[#63728A]">Ищем квартиры…</p>
                            @forelse($this->apartmentMatches as $option)
                                <button type="button" role="option" aria-selected="false"
                                    wire:key="antigoccia-apartment-option-{{ $option->id }}" wire:click="selectApartment({{ $option->id }})" class="flex min-h-12 w-full items-center gap-3 rounded-[14px] px-3 py-2 text-left transition-colors hover:bg-[#F0F5FA] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#3181BB]">
                                    <x-heroicon-o-building-office-2 class="size-4 shrink-0 text-[#667D9A]" />
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-[13px] font-semibold text-[#253854]">{{ $option->name }}</span>
                                        @if($option->address)<span class="block truncate text-[11px] text-[#7D8AA0]">{{ $option->address }}</span>@endif
                                    </span>
                                    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#A0AAB7]" />
                                </button>
                            @empty
                                <p class="px-3 py-4 text-center text-[13px] text-[#7D8AA0]">Ничего не найдено. Попробуйте другой адрес.</p>
                            @endforelse
                        </div>
                    @endif
                    @error('apartmentId') <p role="alert" class="mt-2 text-[12px] font-medium text-red-700">{{ $message }}</p> @enderror
                </div>

                @if($this->apartment)
                    @if($this->application)
                        <div class="flex items-center justify-between gap-3 rounded-xl bg-[#F4F8FC] px-4 py-3">
                            <span class="text-[13px] text-[#64758D]">Покрытие нанесено</span>
                            <span class="text-[13px] font-bold text-[#20386B]">{{ $this->application->applied_on->format('d.m.Y') }}</span>
                        </div>
                    @else
                        <div>
                            <label for="antigoccia-coating-date" class="mb-2 block text-[13px] font-semibold text-[#344460]">Дата обработки <span class="text-[#C84C46]">*</span></label>
                            <input id="antigoccia-coating-date" data-antigoccia-field="coatingDate" type="date" wire:model="coatingDate" max="{{ $cleaningDate }}"
                                @disabled($saved) class="min-h-[52px] w-full rounded-xl border border-[#E0E6ED] bg-[#F7F9FB] px-4 text-[14px] text-[#253854] focus:border-[#3181BB] focus:ring-[#3181BB]/20 disabled:opacity-60">
                            @error('coatingDate') <p role="alert" class="mt-2 text-[12px] text-red-700">{{ $message }}</p> @enderror
                        </div>
                    @endif
                @endif

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="antigoccia-date" class="mb-2 block text-[13px] font-semibold text-[#344460]">Дата уборки <span class="text-[#C84C46]">*</span></label>
                        <input id="antigoccia-date" data-antigoccia-field="cleaningDate" type="date" wire:model.live="cleaningDate"
                            max="{{ now('Europe/Rome')->toDateString() }}" @disabled($saved) class="min-h-[52px] w-full rounded-xl border border-[#E0E6ED] bg-[#F7F9FB] px-4 text-[14px] text-[#253854] focus:border-[#3181BB] focus:ring-[#3181BB]/20 disabled:opacity-60">
                        @error('cleaningDate') <p role="alert" class="mt-2 text-[12px] text-red-700">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="antigoccia-last-cleaning" class="mb-2 block text-[13px] font-semibold text-[#344460]">Дней с прошлой уборки <span class="text-[#C84C46]">*</span></label>
                        <input id="antigoccia-last-cleaning" data-antigoccia-field="daysSincePreviousCleaning" type="number" min="0" max="36500" step="1" inputmode="numeric"
                            wire:model="daysSincePreviousCleaning" placeholder="Например, 7" @disabled($saved) class="min-h-[52px] w-full rounded-xl border border-[#E0E6ED] bg-[#F7F9FB] px-4 text-[14px] text-[#253854] outline-none placeholder:text-[#A1ADBA] focus:border-[#3181BB] focus:ring-2 focus:ring-[#3181BB]/20 disabled:opacity-60">
                        @error('daysSincePreviousCleaning') <p role="alert" class="mt-2 text-[12px] text-red-700">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="flex items-center gap-2 border-t border-[#EEF1F5] pt-3 text-[12px] text-[#77859A]">
                    <x-heroicon-o-user-circle class="size-4" />
                    <span>Проверяет: <span class="font-semibold text-[#334562]">{{ auth()->user()->name ?: auth()->user()->telegram_username ?: 'Не указано' }}</span></span>
                </div>
            </div>
        </section>

        @unless($saved)
            @php
                $completion = $this->completion;
            @endphp
            <nav x-show="$wire.stage === 'questions'" class="sticky top-0 z-20 -mx-5 flex gap-1.5 overflow-x-auto bg-[#F5F5F5] px-5 pb-3 pt-2 [scrollbar-width:none]" aria-label="Проверка поверхностей" data-no-page-swipe>
                @foreach(AntigocciaAssessment::SURFACES as $key => $surfaceLabel)
                    <button type="button" wire:click="goSurface('{{ $key }}')" class="flex min-h-10 shrink-0 items-center gap-2 whitespace-nowrap rounded-full px-3.5 py-2 text-[14px] font-medium {{ $activeSurface === $key ? 'bg-[#2A1F1A] text-white' : 'bg-white text-[#2A1F1A]' }}" aria-current="{{ $activeSurface === $key ? 'step' : 'false' }}">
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
                            <fieldset tabindex="-1" data-antigoccia-field="answers.{{ $surface }}.dirt" class="scroll-mt-20 rounded-[22px] bg-white p-4 focus:outline-none {{ $errors->has('answers.'.$surface.'.dirt') ? 'ring-1 ring-red-400 rounded-lg' : '' }}">
                                <legend class="float-left mb-3 w-full text-[16px] font-semibold leading-6 text-[#2A1F1A]">Загрязнение до уборки</legend>
                                <div class="clear-both flex gap-1.5 overflow-x-auto [scrollbar-width:none]" data-no-page-swipe>
                                    @foreach([
                                        0 => ['name' => 'Не видно', 'hint' => 'Чисто', 'tone' => 'border-emerald-300 bg-emerald-50 text-emerald-900'],
                                        1 => ['name' => 'Лёгкое', 'hint' => 'Немного', 'tone' => 'border-amber-300 bg-amber-50 text-amber-900'],
                                        2 => ['name' => 'Сильное', 'hint' => 'Заметно', 'tone' => 'border-red-300 bg-red-50 text-red-900'],
                                    ] as $score => $option)
                                        @php($chosen = (string) $dirt === (string) $score)
                                        <button type="button" wire:click="setDirt('{{ $surface }}', {{ $score }})"
                                            aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="min-h-[48px] min-w-[84px] flex-1 shrink-0 rounded-xl border px-2 py-3 text-center transition-all focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#3181BB] {{ $chosen ? $option['tone'].' ' : 'border-transparent bg-[#F5F5F5] text-[#506079] hover:border-[#BFCFDF]' }}">
                                            <span class="block text-[12px] font-bold leading-4">{{ $option['name'] }}</span>
                                        </button>
                                    @endforeach
                                </div>
                                @error('answers.'.$surface.'.dirt') <p role="alert" class="mt-2 text-[12px] text-red-700">{{ $message }}</p> @enderror
                            </fieldset>

                            <fieldset tabindex="-1" data-antigoccia-field="answers.{{ $surface }}.removal" class="scroll-mt-20 rounded-[22px] bg-white p-4 focus:outline-none {{ $errors->has('answers.'.$surface.'.removal') ? 'ring-1 ring-red-400 rounded-lg' : '' }}">
                                <legend class="float-left mb-3 w-full text-[16px] font-semibold leading-6 text-[#2A1F1A]">Удаление загрязнений</legend>
                                <div class="clear-both flex gap-1.5 overflow-x-auto [scrollbar-width:none]" data-no-page-swipe>
                                    @foreach(\App\Services\Antigoccia\AntigocciaAssessment::REMOVAL_OPTIONS as $value => $option)
                                        @php($chosen = $removal === $value)
                                        <button type="button" wire:click="setRemoval('{{ $surface }}', '{{ $value }}')"
                                            aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="min-h-[64px] min-w-[116px] flex-1 shrink-0 rounded-xl border p-3 text-left transition-all focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#3181BB] {{ $chosen ? 'border-[#3181BB] bg-[#EDF4FC] ' : 'border-transparent bg-[#F5F5F5] hover:border-[#C3D2E3]' }}">
                                            <span class="flex items-start justify-between gap-2">
                                                <span class="text-[14px] font-bold leading-5 text-[#273A57]">{{ $option['label'] }}</span>
                                                @if($chosen)<x-heroicon-s-check-circle class="size-5 shrink-0 text-[#3181BB]" />@endif
                                            </span>
                                            <span class="mt-1 block text-[11px] leading-4 text-[#63728A]">{{ $option['description'] }}</span>
                                        </button>
                                    @endforeach
                                </div>
                                @error('answers.'.$surface.'.removal') <p role="alert" class="mt-2 text-[12px] text-red-700">{{ $message }}</p> @enderror
                            </fieldset>

                            <fieldset tabindex="-1" data-antigoccia-field="answers.{{ $surface }}.remaining" class="scroll-mt-20 rounded-[22px] bg-white p-4 focus:outline-none {{ $errors->has('answers.'.$surface.'.remaining') ? 'ring-1 ring-red-400 rounded-lg' : '' }}">
                                <legend class="float-left mb-3 w-full text-[16px] font-semibold leading-6 text-[#2A1F1A]">Остались загрязнения?</legend>
                                <div class="clear-both flex gap-1.5 overflow-x-auto [scrollbar-width:none]" data-no-page-swipe>
                                    <label class="relative flex min-h-11 min-w-[110px] flex-1 shrink-0 cursor-pointer items-center justify-center gap-2 rounded-xl border px-3 text-[13px] font-bold transition-colors focus-within:ring-2 focus-within:ring-[#3181BB] {{ $remaining === 'no' ? 'border-emerald-300 bg-emerald-50 text-emerald-900' : 'border-transparent bg-[#F5F5F5] text-[#5D6D84]' }}">
                                        <input type="radio" wire:model.live="answers.{{ $surface }}.remaining" name="remaining-{{ $surface }}" value="no" class="sr-only">
                                        <x-heroicon-o-check-circle class="size-5" />
                                        Нет, чисто
                                    </label>
                                    <label class="relative flex min-h-11 min-w-[110px] flex-1 shrink-0 cursor-pointer items-center justify-center gap-2 rounded-xl border px-3 text-[13px] font-bold transition-colors focus-within:ring-2 focus-within:ring-[#3181BB] {{ $remaining === 'yes' ? 'border-red-300 bg-red-50 text-red-900' : 'border-transparent bg-[#F5F5F5] text-[#5D6D84]' }}">
                                        <input type="radio" wire:model.live="answers.{{ $surface }}.remaining" name="remaining-{{ $surface }}" value="yes" class="sr-only">
                                        <x-heroicon-o-exclamation-circle class="size-5" />
                                        Да, остались
                                    </label>
                                </div>
                                @error('answers.'.$surface.'.remaining') <p role="alert" class="mt-2 text-[12px] text-red-700">{{ $message }}</p> @enderror
                            </fieldset>

                            <div tabindex="-1" data-antigoccia-field="photos.{{ $surface }}" class="scroll-mt-20 rounded-[22px] border focus:outline-none {{ $state['needs_photo'] && ! $state['has_photo'] ? 'border-red-200 bg-[#FFF7F6]' : 'border-transparent bg-white' }} p-4">
                                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-2">
                                        <x-heroicon-o-camera class="size-5 {{ $state['needs_photo'] ? 'text-red-600' : 'text-[#607B9C]' }}" />
                                        <span class="text-[13px] font-bold text-[#30435E]">Фото поверхности</span>
                                    </div>
                                    <span class="text-[11px] font-semibold {{ $state['needs_photo'] ? 'text-red-700' : 'text-[#75869B]' }}">
                                        {{ $state['needs_photo'] ? 'Обязательно' : 'Необязательно' }}
                                    </span>
                                </div>
                                @if($state['needs_photo'] && ! $state['has_photo'])
                                    <p class="mb-3 text-[12px] leading-5 text-red-700">Добавьте фото загрязнений.</p>
                                @endif

                                @if($state['has_photo'])
                                    <div class="mb-3 flex items-center gap-3 rounded-[15px] border border-[#DEE9F2] bg-white p-2.5">
                                        <img src="{{ $photos[$surface]->temporaryUrl() }}" alt="Загруженное фото поверхности {{ $label }}" class="size-20 shrink-0 rounded-[11px] bg-[#EEF2F6] object-cover">
                                        <div class="min-w-0 flex-1">
                                            <p class="text-[13px] font-bold text-[#2B5F51]">Фото добавлено</p>
                                        </div>
                                        <button type="button" wire:click="removePhoto('{{ $surface }}')" aria-label="Удалить фото {{ $label }}" class="flex size-10 shrink-0 items-center justify-center rounded-[12px] text-red-700 hover:bg-red-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-600">
                                            <x-heroicon-o-trash class="size-5" />
                                        </button>
                                    </div>
                                @endif

                                <label for="photo-{{ $surface }}" class="relative flex min-h-[54px] cursor-pointer items-center justify-center gap-2 rounded-[15px] border border-dashed border-[#9FB7D1] bg-white px-3 text-[13px] font-bold text-[#285A91] transition-colors hover:bg-[#EDF4FB] focus-within:ring-2 focus-within:ring-[#3181BB]">
                                    <x-heroicon-o-photo class="size-5" />
                                    {{ $state['has_photo'] ? 'Заменить фотографию' : 'Добавить фотографию' }}
                                    <input id="photo-{{ $surface }}" type="file" accept="image/jpeg,image/png,image/webp"
                                        wire:key="antigoccia-photo-input-{{ $surface }}-{{ $state['has_photo'] ? 'present' : 'empty' }}"
                                        wire:model="photos.{{ $surface }}" aria-label="Фото поверхности {{ $label }}" class="absolute inset-0 h-full w-full cursor-pointer opacity-0">
                                </label>
                                <p wire:loading wire:target="photos.{{ $surface }}" role="status" class="mt-2 text-[12px] font-semibold text-[#2865A3]">Загружаем фотографию…</p>
                                @error('photos.'.$surface) <p role="alert" class="mt-2 text-[12px] font-medium text-red-700">{{ $message }}</p> @enderror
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
            <div class="tris-page-actions" data-tris-page-actions>
                <div class="tris-page-actions-inner">
                    @if($stage === 'setup')
                        <a href="{{ ($returnApartment = \App\Services\Apartments\ApartmentReturn::resolve(request()->query('fromApartment'))) ? route('page-apartments.show', $returnApartment) : route('page-checks') }}" data-tris-restore-scroll class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></a>
                    @else
                        <button type="button" wire:click="previousStep" class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></button>
                    @endif
                    <div class="tris-page-actions-content">
                        @if($stage === 'setup')
                            <button type="button" wire:click="startQuestions" class="tris-action-primary {{ $apartmentId ? 'bg-[#B9DCFB] text-[#183C61]' : 'bg-[#E4E4E4] text-[#777]' }}">Далее</button>
                        @elseif($stage === 'questions')
                            <button type="button" wire:click="nextSurface" wire:loading.attr="disabled" wire:target="photos.*" class="tris-action-primary {{ ($completion['items'][$activeSurface]['complete'] ?? false) ? 'bg-[#B9DCFB] text-[#183C61]' : 'bg-[#E4E4E4] text-[#777]' }}">Далее</button>
                        @else
                            <button type="submit" form="antigoccia-form" wire:loading.attr="disabled" wire:target="submit,photos.*" class="tris-action-primary bg-[#B9DCFB] text-[#183C61] disabled:opacity-50">
                                <span wire:loading.remove wire:target="submit">Завершить</span><span wire:loading wire:target="submit">Сохранение…</span>
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        @endunless

        <section x-show="$wire.stage === 'setup' || $wire.saved" class="overflow-hidden rounded-[24px] bg-white">
            <button type="button" wire:click="$toggle('showMyReports')"
                aria-expanded="{{ $showMyReports ? 'true' : 'false' }}" class="flex min-h-14 w-full items-center justify-between gap-3 px-5 text-left focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#3181BB]">
                <span class="flex items-center gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-2xl bg-[#F0F4FA] text-[#315E93]">
                        <x-heroicon-o-clock class="size-5" />
                    </span>
                    <span>
                        <span class="block text-[16px] font-bold text-[#243550]">Мои ответы</span>
                    </span>
                </span>
                <span class="flex items-center gap-1.5 text-[12px] font-semibold text-[#37699C]">
                    {{ $showMyReports ? 'Скрыть' : 'Открыть' }}
                    <x-heroicon-o-chevron-down class="size-4 transition-transform {{ $showMyReports ? 'rotate-180' : '' }}" />
                </span>
            </button>
            @if($showMyReports)
                <div class="space-y-2 border-t border-[#EEF1F5] px-4 py-4">
                    @forelse($this->myReports as $report)
                        <article wire:key="antigoccia-own-report-{{ $report->id }}" class="rounded-xl border border-[#E8EDF2] bg-[#F8FAFC] p-3.5">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate text-[13px] font-bold text-[#283B56]">{{ $report->apartment?->name ?? 'Квартира' }}</p>
                                    <p class="mt-1 text-[11px] text-[#8795A8]">{{ $report->cleaning_date->format('d.m.Y') }}</p>
                                    <span class="mt-2 inline-flex rounded-full px-2.5 py-1 text-[11px] font-semibold {{ $report->remaining ? 'bg-red-100 text-red-800' : 'bg-emerald-100 text-emerald-800' }}">
                                        {{ $report->remaining ? 'Есть остатки' : 'Без остатков' }}
                                    </span>
                                </div>
                                <button type="button" wire:click="requestDelete({{ $report->id }})" class="min-h-10 shrink-0 rounded-full border border-[#E6EAF0] bg-white px-3.5 text-[12px] font-bold text-[#B44747] hover:bg-red-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-600">
                                    Удалить
                                </button>
                            </div>
                            @if($deleteCandidateId === $report->id)
                                <div class="mt-3 rounded-[15px] border border-red-200 bg-red-50 p-3.5">
                                    <p class="text-[13px] font-bold text-red-900">Удалить эту анкету?</p>
                                    <p class="mt-1 text-[12px] leading-5 text-red-800">Ответ и прикреплённые фотографии будут удалены.</p>
                                    <div class="mt-3 flex flex-wrap gap-2">
                                        <button type="button" wire:click="deleteMyReport" wire:loading.attr="disabled" wire:target="deleteMyReport" class="min-h-11 rounded-[13px] bg-red-700 px-4 text-[13px] font-bold text-white disabled:opacity-50">Да, удалить</button>
                                        <button type="button" wire:click="cancelDelete" class="min-h-11 rounded-[13px] bg-white px-4 text-[13px] font-semibold text-[#344460]">Отмена</button>
                                    </div>
                                </div>
                            @endif
                        </article>
                    @empty
                        <div class="py-8 text-center">
                            <x-heroicon-o-clipboard-document-check class="mx-auto size-9 text-[#A8B5C5]" />
                            <p class="mt-3 text-[13px] font-semibold text-[#677790]">Анкет пока нет</p>
                        </div>
                    @endforelse
                    @if($this->myReports->hasPages())
                        <div class="pt-3">{{ $this->myReports->links() }}</div>
                    @endif
                </div>
            @endif
        </section>
    </main>
</div>
