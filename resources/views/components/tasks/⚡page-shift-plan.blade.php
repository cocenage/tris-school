<?php

use App\Models\ShiftDuty;
use App\Models\ShiftPlan;
use App\Models\User;
use App\Services\RolePreviewContext;
use App\Services\ShiftPlanService;
use App\Services\Tasks\DailyTaskSettings;
use App\Services\StaffDirectory;
use App\Services\Telegram\ScheduledControlTypes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public string $date = '';
    public array $assignments = [];
    public array $work = [];

    #[Locked]
    public array $calendarStatuses = [];

    #[Locked]
    public bool $editing = false;

    #[Locked]
    public ?string $revision = null;

    #[Locked]
    public string $stage = 'setup';

    #[Locked]
    public ?int $activeIndex = null;

    public function boot(): void
    {
        abort_unless(auth()->user() && \App\Services\Tasks\DailyTaskSettings::canPlan(auth()->user()), 403);
        app(RolePreviewContext::class)->assertWritable();
    }

    public function mount(): void
    {
        $now = CarbonImmutable::now('Europe/Rome');
        $requested = request()->query('date');
        if ($requested !== null) {
            abort_unless(is_string($requested) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $requested), 404);
            [$year, $month, $day] = array_map('intval', explode('-', $requested));
            abort_unless(checkdate($month, $day, $year), 404);
            abort_unless(in_array($requested, ShiftPlanService::allowedDates($now), true)
                || ($this->ready && $requested < $now->toDateString()
                    && ShiftPlan::query()->whereDate('date', $requested)->whereNotNull('published_at')->exists()), 404);
        }
        $this->date = $requested ?? ($this->ready ? ShiftPlanService::defaultDate($now) : $now->addDay()->toDateString());
        if ($this->ready) {
            $this->loadDay();
        }
    }

    public function selectDate(string $date): void
    {
        abort_unless($this->ready && in_array($date, ShiftPlanService::allowedDates(CarbonImmutable::now('Europe/Rome')), true), 422);
        if ($date === $this->date) {
            return;
        }
        $this->date = $date;
        $this->loadDay();
        $this->dispatch('shift-menu-close');
        $this->dispatch('shift-scroll-top');
    }

    #[Computed]
    public function ready(): bool
    {
        return Schema::hasTable('shift_plans');
    }

    #[Computed]
    public function published(): ?ShiftPlan
    {
        return $this->ready ? ShiftPlan::query()->whereDate('date', $this->date)->first() : null;
    }

    #[Computed]
    public function people()
    {
        return DailyTaskSettings::subjects(DailyTaskSettings::PLAN, ['admin', 'supervisor'])->orderBy('name')->get();
    }

    private function loadDay(): void
    {
        $this->resetValidation();
        unset($this->published, $this->people, $this->workingIndices, $this->districtOwners);
        $this->editing = false;
        $this->revision = null;
        $this->stage = 'setup';
        $this->activeIndex = null;
        $this->work = \App\Services\Tasks\ShiftPlanWork::rows($this->published);
        if ($this->published) {
            if ($this->published->published_at === null) {
                $this->editPlan();

                return;
            }
            $this->assignments = $this->published->assignments;

            return;
        }

        $existing = ShiftDuty::query()->whereDate('date', $this->date)->get()->groupBy('user_id');
        $this->calendarStatuses = app(ShiftPlanService::class)->calendarStatuses($this->people, $this->date);
        $this->assignments = $this->people->map(function (User $person) use ($existing): array {
            $districts = $existing->get($person->id, collect())->pluck('district_key')->all();
            $status = $this->calendarStatuses[$person->id] ?? 'unknown';

            return [
                'user_id' => $person->id, 'name' => $person->name,
                'activities' => $status === 'work' && $districts !== [] ? ['duty'] : [],
                'districts' => $districts, 'note' => '',
            ];
        })->all();
    }

    public function editPlan(): void
    {
        abort_unless($this->published !== null, 404);
        abort_unless(in_array($this->date, ShiftPlanService::allowedDates(CarbonImmutable::now('Europe/Rome')), true), 403);
        $plan = $this->published;
        $this->resetValidation();
        $this->revision = ShiftPlanService::revision($plan);
        $this->calendarStatuses = app(ShiftPlanService::class)->calendarStatuses($this->people, $this->date);
        $previous = collect($plan->assignments)->keyBy('user_id');
        foreach ($previous as $id => $row) {
            if (isset($row['calendar_adjustment_id']) && ($this->calendarStatuses[$id] ?? null) === 'off') {
                $this->calendarStatuses[$id] = 'work';
            }
        }
        $this->assignments = $this->people->map(function (User $person) use ($previous): array {
            $row = $previous->get($person->id, []);
            $working = ($this->calendarStatuses[$person->id] ?? 'unknown') === 'work';

            return [
                'user_id' => $person->id, 'name' => $person->name,
                'activities' => $working ? ShiftPlanService::activitiesFor($row) : [],
                'districts' => $working ? ($row['districts'] ?? []) : [],
                'note' => $row['note'] ?? '',
            ];
        })->all();
        $this->work = \App\Services\Tasks\ShiftPlanWork::rows($plan);
        $this->editing = true;
        $this->stage = 'setup';
        $this->activeIndex = null;
        $this->dispatch('shift-scroll-top');
    }

    public function cancelEdit(): void
    {
        $this->loadDay();
    }

    #[Computed]
    public function workingIndices(): array
    {
        return collect($this->assignments)->filter(fn ($row) => ($this->calendarStatuses[$row['user_id']] ?? 'unknown') === 'work')->keys()->values()->all();
    }

    #[Computed]
    public function districtOwners(): array
    {
        $owners = [];
        foreach ($this->workingIndices as $index) {
            $row = $this->assignments[$index];
            if (in_array('duty', $row['activities'], true)) {
                foreach (array_unique($row['districts']) as $district) {
                    $owners[$district][] = $row['user_id'];
                }
            }
        }

        return $owners;
    }

    public function remainingFor(int $index): int
    {
        if (! in_array($index, $this->workingIndices, true)) {
            return 0;
        }
        $row = $this->assignments[$index];
        if (! $row['activities']) {
            return 1;
        }
        if (in_array('off', $row['activities'], true)) {
            return trim($row['note'] ?? '') === '' ? 1 : 0;
        }
        if (! in_array('duty', $row['activities'], true)) {
            return 0;
        }
        if (! $row['districts']) {
            return 1;
        }

        foreach ($row['districts'] as $district) {
            if (count($this->districtOwners[$district] ?? []) > 1) {
                return 1;
            }
        }

        return 0;
    }

    public function goPerson(int $index): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(in_array($index, $this->workingIndices, true), 422);
        $this->resetValidation('person');
        $this->activeIndex = $index;
        $this->stage = 'questions';
        $this->dispatch('shift-menu-open');
    }

    public function nextPerson(): void
    {
        if ($this->stage !== 'questions' || ! in_array($this->activeIndex, $this->workingIndices, true)) {
            return;
        }

        $index = $this->activeIndex;
        $this->resetValidation('person');
        if ($this->remainingFor($index)) {
            $row = $this->assignments[$index];
            $field = empty($row['activities']) ? 'activities' : (in_array('off', $row['activities'], true) ? 'reason' : 'districts');
            $message = match ($field) {
                'activities' => 'Назначьте обязанности.',
                'reason' => 'Укажите причину выходного.',
                default => empty($row['districts']) ? 'Выберите районы дежурства.' : 'У района может быть только один дежурный.',
            };
            $this->addError('person', $message);
            $this->dispatch('shift-invalid', field: $field);
            return;
        }

        $this->previousStep();
    }

    public function previousStep(): void
    {
        $this->resetValidation('person');
        $this->stage = 'setup';
        $this->activeIndex = null;
        $this->dispatch('shift-menu-close');
    }

    public function toggleActivity(int $index, string $activity): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(isset($this->assignments[$index], ShiftPlanService::ACTIVITIES[$activity]), 422);
        abort_unless(($this->calendarStatuses[$this->assignments[$index]['user_id']] ?? 'unknown') === 'work', 403);
        $current = $this->assignments[$index]['activities'];
        if ($activity === 'off') {
            abort_unless($this->people->firstWhere('id', $this->assignments[$index]['user_id'])?->role === 'supervisor', 403);
            $this->assignments[$index]['activities'] = in_array('off', $current, true) ? [] : ['off'];
            $this->assignments[$index]['districts'] = [];
            $this->assignments[$index]['note'] = '';
        } elseif (in_array('off', $current, true)) {
            $this->assignments[$index]['activities'] = [$activity];
            $this->assignments[$index]['note'] = '';
        } else {
            $this->assignments[$index]['activities'] = in_array($activity, $current, true)
                ? array_values(array_diff($current, [$activity]))
                : [...$current, $activity];
        }
        unset($this->districtOwners, $this->workPeople);
        $this->resetValidation('person');
    }

    public function toggleDistrict(int $index, string $district): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(isset($this->assignments[$index], ScheduledControlTypes::DISTRICTS[$district]), 422);
        abort_unless(($this->calendarStatuses[$this->assignments[$index]['user_id']] ?? 'unknown') === 'work', 403);
        $current = $this->assignments[$index]['districts'];
        $this->assignments[$index]['districts'] = in_array($district, $current, true)
            ? array_values(array_diff($current, [$district]))
            : [...$current, $district];
        unset($this->districtOwners);
        $this->resetValidation('person');
    }

    public function toggleAllDistricts(int $index): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(isset($this->assignments[$index]), 422);
        abort_unless(($this->calendarStatuses[$this->assignments[$index]['user_id']] ?? 'unknown') === 'work', 403);
        $all = array_keys(ScheduledControlTypes::DISTRICTS);
        $this->assignments[$index]['districts'] = count($this->assignments[$index]['districts']) === count($all) ? [] : $all;
        unset($this->districtOwners);
        $this->resetValidation('person');
    }

    #[Computed]
    public function workPeople()
    {
        $people = DailyTaskSettings::subjects(DailyTaskSettings::PLAN)->orderBy('name')->get();
        $statuses = app(ShiftPlanService::class)->calendarStatuses($people, $this->date);

        $draft = collect($this->assignments)->keyBy('user_id');
        return $people->filter(fn ($person) => ! in_array('off', $draft->get($person->id)['activities'] ?? [], true)
            && (($this->calendarStatuses[$person->id] ?? $statuses[$person->id] ?? null) === 'work'))->values();
    }

    #[Computed]
    public function workSubjects()
    {
        return DailyTaskSettings::subjects(DailyTaskSettings::PLAN, ['cleaner', 'supervisor'])->orderBy('name')->get();
    }

    #[Computed]
    public function workApartments()
    {
        return app(\App\Services\Apartments\ApartmentAccessService::class)->visibleQuery(auth()->user())
            ->where('is_active', true)->orderBy('name')->get();
    }

    public function addWork(): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_if(count($this->work) >= 100, 422);
        $this->work[] = [
            'key' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'cleaning',
            'assignees' => [], 'apartment_id' => null, 'subject_employee_id' => null,
            'start' => '09:00', 'end' => null, 'title' => '', 'note' => '',
        ];
    }

    public function removeWork(int $index): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(isset($this->work[$index]), 404);
        array_splice($this->work, $index, 1);
    }

    public function toggleWorkAssignee(int $index, int $id): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(isset($this->work[$index]) && $this->workPeople->contains('id', $id), 422);
        $ids = array_map('intval', $this->work[$index]['assignees'] ?? []);
        $this->work[$index]['assignees'] = in_array($id, $ids, true)
            ? array_values(array_diff($ids, [$id])) : [...$ids, $id];
    }

    public function publish(ShiftPlanService $service): void
    {
        abort_unless($this->ready, 503);
        abort_if($this->published !== null && ! $this->editing, 409);
        try {
            $service->publish(auth()->user(), $this->date, $this->assignments, $this->revision, $this->work);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (ShiftPlan::query()->whereDate('date', $this->date)->exists()) {
                throw ValidationException::withMessages(['date' => 'План уже опубликован другим администратором. Обновите страницу.']);
            }
            throw $e;
        }
        $this->loadDay();
        $this->dispatch('shift-scroll-top');
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

<div data-tris-shift-planner data-shift-layout="v2" class="tris-shift-planner min-h-full bg-white text-[#111111] [font-family:Manrope,Akt,sans-serif]" style="--focus-gutter:clamp(22px,6vw,32px);--focus-date-top:max(clamp(42px,6.7vh,60px),env(safe-area-inset-top,0px));padding:var(--focus-date-top) var(--focus-gutter) 20px;font-synthesis:none" x-data="{
        openingPerson: false, pendingPersonName: '', openingError: false,
        async openPerson(index, name) {
            if (this.openingPerson) return;
            const sheet = document.getElementById('tris-sheet-shiftPerson');
            if (!sheet || sheet.open) return;
            this.openingPerson = true;
            this.pendingPersonName = name;
            this.openingError = false;
            sheet.dispatchEvent(new Event('tris-sheet-open', { bubbles: true }));
            if (!sheet.open) sheet.showModal();
            try {
                await this.$wire.goPerson(index);
                if (!sheet.open && this.$wire.stage === 'questions') await this.$wire.previousStep();
            } catch (error) {
                this.openingError = true;
                if (sheet.open) sheet.close();
            } finally { this.openingPerson = false; }
        }
    }"
    x-on:shift-scroll-top.window="$el.closest('main')?.scrollTo({top: 0, behavior: 'instant'})"
    x-on:shift-invalid.window="const field = $event.detail.field; $nextTick(() => $el.querySelector('[data-shift-field=' + field + ']')?.scrollIntoView({block:'center',behavior:'smooth'}))">
    <form wire:submit="publish" class="mx-auto max-w-2xl">
        @php
            $pageErrors = collect($errors->getMessages())->except('person')->flatten()->all();
            $mobilePlanner = \App\Services\MobilePreview::usesShell(request());
            $backUrl = $mobilePlanner ? route('page-home', ['planner' => 1, 'from_shift' => $date]) : route('page-home');
            $myCalendarUrl = $mobilePlanner ? route('page-home', ['calendar' => 'mine', 'day' => $date]) : route('page-profile.calendar', ['day' => $date, 'month' => substr($date, 0, 7)]);
        @endphp
        <x-mobile.shift-date :date="$date" :focus-aligned="$mobilePlanner" />

        @if($pageErrors)
            <div role="alert" class="mb-4 space-y-1 text-[14px] text-[#C53B32]">
                @foreach($pageErrors as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        @if(!$this->ready)
            <p class="py-4 text-[14px] text-[#858585]">График дежурств пока недоступен.</p>
            <x-mobile.page-action-bar class="tris-shift-actions" :back="$backUrl" />
        @else
            @php
                $plan = $this->published;
                $readonly = $plan && !$editing;
                $peopleById = ($readonly ? User::query()->whereIn('id', collect($plan->assignments)->pluck('user_id'))->get() : $this->people)->keyBy('id');
                $rows = collect($readonly ? $plan->assignments : $assignments);
                $statusFor = fn ($row) => $readonly
                    ? ($row['calendar_status'] ?? (($row['duty'] ?? '') === 'off' ? 'off' : 'work'))
                    : ($calendarStatuses[$row['user_id']] ?? 'unknown');
                $working = $rows->filter(fn ($row) => $statusFor($row) === 'work');
                $ordered = $working->union($rows->diffKeys($working));
                $canPublish = ($rows->isNotEmpty() || (DailyTaskSettings::subjectIds(DailyTaskSettings::PLAN) !== null && count($work) > 0)) && $working->keys()->every(fn ($index) => $this->remainingFor($index) === 0);
            @endphp

            <section data-shift-plan-content aria-label="График дежурств">
                <p x-cloak x-show="openingError" role="alert" class="mb-2 text-[13px] text-[#C53B32]">Не удалось открыть назначения. Попробуйте ещё раз.</p>
                <div class="flex min-h-[44px] items-center justify-between gap-2">
                    <h1 class="tris-shift-title">График дежурств</h1>
                    @if(auth()->user()?->role === 'supervisor')
                        <a href="{{ $myCalendarUrl }}" @if($mobilePlanner) wire:navigate @endif class="shrink-0 text-[12px] font-medium text-[#317AB4] no-underline">Календарь супервизора</a>
                    @endif
                    @if($readonly)<span class="text-[12px] text-[#417850]">Опубликовано</span>@endif
                </div>
                <div>
                    @forelse($ordered as $index => $row)
                        @php
                            $person = $peopleById->get($row['user_id']);
                            $status = $statusFor($row);
                            $activities = ShiftPlanService::activitiesFor($row);
                            $zones = in_array('duty', $activities, true) ? array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts'] ?? []) : [];
                            $editablePerson = !$readonly && $status === 'work';
                            $calendarHref = null;
                            if ($status === 'off' && $person?->role === 'supervisor' && ($person->id === auth()->id() || auth()->user()->can('view-employee-calendars'))) {
                                $calendarHref = $person->id === auth()->id() ? $myCalendarUrl : ($mobilePlanner
                                    ? route('page-home', ['calendar' => 'employee', 'employee' => $person->id, 'day' => $date])
                                    : route('employees.calendar', ['employee' => $person->id, 'day' => $date, 'month' => substr($date, 0, 7)]));
                            }
                            $rowClass = 'tris-shift-person flex min-h-[60px] w-full items-center gap-[7px] border-b border-dashed border-[#D9D9D9] text-left';
                        @endphp
                        @if($editablePerson)
                            <button type="button" wire:key="shift-person-{{ $row['user_id'] }}" x-on:click="openPerson({{ $index }}, @js($row['name']))" class="{{ $rowClass }} tris-mobile-press">
                        @elseif($calendarHref)
                            <a wire:key="shift-person-{{ $row['user_id'] }}" href="{{ $calendarHref }}" @if($mobilePlanner) wire:navigate @endif class="{{ $rowClass }} tris-mobile-press no-underline text-[#111111]">
                        @else
                            <div wire:key="shift-person-{{ $row['user_id'] }}" class="{{ $rowClass }}">
                        @endif
                            <span class="tris-shift-avatar relative mr-1 grid size-8 shrink-0 place-items-center overflow-hidden rounded-full bg-[#E4E4E4] text-[12px] font-semibold text-[#777777]">
                                @if($person && filled($person->avatar_url))
                                    <img src="{{ $person->avatar_url }}" alt="" class="absolute inset-0 size-full object-cover" loading="lazy" decoding="async">
                                @else
                                    {{ collect(preg_split('/\s+/u', trim($row['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [])->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') }}
                                @endif
                            </span>
                            <span class="tris-shift-person-copy grid min-h-[60px] min-w-0 flex-1 content-center gap-1 py-3">
                                <span class="block break-words text-[clamp(14px,3.4vw,17px)] font-semibold leading-[1.25] text-[#111111] no-underline">{{ $row['name'] }}</span>
                                <span class="block break-words text-[clamp(13px,3.2vw,15px)] font-normal leading-[1.35] text-[#777777]">{{ $status !== 'work' ? StaffDirectory::statusLabel($status) : ($activities ? ShiftPlanService::assignmentTitle($row) : 'Назначить') }}@if($zones) · {{ count($zones) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' · ', $zones) }}@endif</span>
                                @if(filled($row['note'] ?? null))<span class="block whitespace-pre-wrap break-words text-[13px] leading-[1.35] text-[#777777]">{{ $row['note'] }}</span>@endif
                            </span>
                            @if($editablePerson || $calendarHref)<span class="grid h-11 w-[22px] shrink-0 place-items-center text-[#999999]"><svg viewBox="0 0 24 24" fill="none" class="size-4" aria-hidden="true"><path d="m9 6 6 6-6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>@endif
                        @if($editablePerson)</button>@elseif($calendarHref)</a>@else</div>@endif

                    @empty
                        <p class="py-4 text-[14px] text-[#777777]">Нет сотрудников</p>
                    @endforelse
                </div>
            </section>

            @if($readonly)
                <x-mobile.page-action-bar class="tris-shift-actions" :back="$backUrl">
                    @if(in_array($date, ShiftPlanService::allowedDates(CarbonImmutable::now('Europe/Rome')), true))
                        <button type="button" wire:click="editPlan" class="tris-action-primary">Изменить график</button>
                    @endif
                </x-mobile.page-action-bar>
            @else
                @if($editing)
                    <button type="button" wire:click="cancelEdit" wire:confirm="Отменить несохранённые изменения?" class="mt-4 w-full py-3 text-center text-[14px] text-[#777]">Отменить изменения</button>
                @endif
                <x-mobile.page-action-bar class="tris-shift-actions" :back="$backUrl">
                    <button type="submit" class="tris-action-primary" @disabled(!$canPublish) wire:loading.attr="disabled" wire:target="publish" wire:confirm="{{ $editing ? 'Сохранить изменения графика?' : 'Опубликовать график на '.CarbonImmutable::parse($date, 'Europe/Rome')->format('d.m').'?' }}">
                        <span wire:loading.remove wire:target="publish">{{ $editing ? 'Сохранить' : 'Опубликовать график' }}</span>
                        <span wire:loading wire:target="publish">Сохраняем…</span>
                    </button>
                </x-mobile.page-action-bar>
                <x-mobile.bottom-sheet :title="$stage === 'questions' && $activeIndex !== null && $working->has($activeIndex) ? $working->get($activeIndex)['name'] : 'Назначения'" ref="shiftPerson" compact-typography :show-close="false" :footer-divider="false" wire:ignore.self
                    x-on:shift-menu-open.window="$nextTick(() => { if (!openingPerson && !$el.open) $el.showModal() })"
                    x-on:shift-menu-close.window="if ($el.open) $el.close()"
                    x-on:close="if (!openingPerson && $wire.stage === 'questions') $wire.previousStep()">
                    <x-slot:heading>
                        <span x-text="openingPerson ? pendingPersonName : $el.dataset.serverTitle" data-server-title="{{ $stage === 'questions' && $activeIndex !== null && $working->has($activeIndex) ? $working->get($activeIndex)['name'] : 'Назначения' }}">{{ $stage === 'questions' && $activeIndex !== null && $working->has($activeIndex) ? $working->get($activeIndex)['name'] : 'Назначения' }}</span>
                    </x-slot:heading>
                    <div x-cloak x-show="openingPerson" role="status" aria-label="Загрузка назначений" class="min-h-[160px] space-y-3 py-3">
                        @for($placeholder = 0; $placeholder < 3; $placeholder++)
                            <div aria-hidden="true" class="h-10 rounded-xl bg-[#F5F5F5] motion-safe:animate-pulse"></div>
                        @endfor
                    </div>
                    @if($stage === 'questions' && $activeIndex !== null && $working->has($activeIndex))
                        @php
                            $row = $working->get($activeIndex);
                            $activities = $row['activities'];
                        @endphp
                        <div wire:key="shift-editor-{{ $row['user_id'] }}" x-show="!openingPerson" class="space-y-4">
                            <section data-shift-field="activities">
                                @if($errors->has('person') && !$activities)<p role="alert" class="mb-2 text-[13px] text-[#C53B32]">{{ $errors->first('person') }}</p>@endif
                                <div>
                                    @foreach(ShiftPlanService::ACTIVITIES as $key => $label)
                                        @continue($key === 'off' && $peopleById->get($row['user_id'])?->role !== 'supervisor')
                                        @php
                                            $chosen = in_array($key, $activities, true);
                                        @endphp
                                        <button type="button" wire:click="toggleActivity({{ $activeIndex }}, '{{ $key }}')" @if($key === 'off' && !$chosen && $activities) wire:confirm="Снять другие назначения и выбрать выходной?" @endif aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="tris-mobile-press flex min-h-[48px] w-full items-center gap-3 border-b border-dashed border-[#D9D9D9] py-3 text-left text-[15px] {{ $chosen ? 'font-semibold text-[#111111]' : 'font-medium text-[#777777]' }}">
                                            <span class="flex-1">{{ $label }}</span>
                                            @if($chosen)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                        </button>
                                    @endforeach
                                </div>
                            </section>

                            @if(in_array('duty', $activities, true))
                                <section data-shift-field="districts" class="pt-1">
                                    <div class="mb-2 flex items-center justify-between gap-2 px-1">
                                        <h3 class="text-[13px] font-medium text-[#777777]">Районы</h3>
                                        <button type="button" wire:click="toggleAllDistricts({{ $activeIndex }})" class="text-[13px] font-medium text-[#555555]">{{ count($row['districts']) === count(ScheduledControlTypes::DISTRICTS) ? 'Снять все' : 'Все зоны' }}</button>
                                    </div>
                                    @if($errors->has('person') && $activities)<p role="alert" class="mb-2 text-[13px] text-[#C53B32]">{{ $errors->first('person') }}</p>@endif
                                    <div class="grid grid-cols-2 gap-1.5">
                                        @foreach(ScheduledControlTypes::DISTRICTS as $key => $label)
                                            @php
                                                $chosen = in_array($key, $row['districts'], true);
                                                $overlap = $chosen && count($this->districtOwners[$key] ?? []) > 1;
                                                $otherNames = $working->filter(fn ($other) => $other['user_id'] !== $row['user_id'] && in_array($other['user_id'], $this->districtOwners[$key] ?? [], true))->pluck('name')->implode(', ');
                                            @endphp
                                            <button type="button" wire:click="toggleDistrict({{ $activeIndex }}, '{{ $key }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="tris-mobile-press flex min-h-11 items-center gap-1.5 rounded-[15px] px-3 py-2 text-left text-[13px] font-medium {{ $overlap ? 'bg-[#FFF1F0] text-[#C53B32]' : ($chosen ? 'bg-[#E4E4E4]' : 'bg-[#F5F5F5]') }}">
                                                <span class="min-w-0 flex-1 break-words">{{ $label }}@if($otherNames)<span class="block text-[11px] font-normal text-[#777]">{{ $otherNames }}</span>@endif</span>
                                                @if($overlap)<x-heroicon-o-exclamation-circle class="size-4 shrink-0" />@elseif($chosen)<x-heroicon-o-check class="size-4 shrink-0" />@endif
                                            </button>
                                        @endforeach
                                    </div>
                                </section>
                            @endif

                            @if(in_array('off', $activities, true))
                                <section data-shift-field="reason">
                                    <label class="block mb-2 text-[13px] font-medium text-[#555]">Причина выходного (обязательно)</label>
                                    @error('person')<p role="alert" class="mb-2 text-[13px] text-[#C53B32]">{{ $message }}</p>@enderror
                                    <textarea aria-label="Причина выходного" wire:model="assignments.{{ $activeIndex }}.note" maxlength="300" rows="2" placeholder="Укажите причину выходного" class="block w-full resize-none rounded-[16px] border-0 bg-[#F5F5F5] px-3 py-3 text-[16px] leading-5 outline-none placeholder:text-[#858585] focus:ring-0" style="box-shadow:none"></textarea>
                                </section>
                            @endif
                        </div>
                    @endif
                    <x-slot:footer>
                        <button type="button" wire:click="nextPerson" x-bind:disabled="openingPerson" wire:loading.attr="disabled" class="tris-action-primary w-full !min-h-[50px]">Готово</button>
                    </x-slot:footer>
                </x-mobile.bottom-sheet>
            @endif
        @endif
    </form>
</div>
