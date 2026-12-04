<?php

use App\Models\ShiftDuty;
use App\Models\ShiftPlan;
use App\Models\User;
use App\Services\RolePreviewContext;
use App\Services\ShiftPlanService;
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
        abort_unless(auth()->user()?->isApproved() && auth()->user()->role === 'admin', 403);
        app(RolePreviewContext::class)->assertWritable();
    }

    public function mount(): void
    {
        $this->date = now('Europe/Rome')->addDay()->toDateString();
        if ($this->ready) {
            $this->loadDay();
        }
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
        return User::query()->activeStaff()->whereIn('role', ['admin', 'supervisor'])->orderBy('name')->get();
    }

    private function loadDay(): void
    {
        $this->resetValidation();
        unset($this->published, $this->people, $this->workingIndices, $this->districtOwners);
        $this->editing = false;
        $this->revision = null;
        $this->stage = 'setup';
        $this->activeIndex = null;
        if ($this->published) {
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
        $plan = $this->published;
        $this->resetValidation();
        $this->revision = ShiftPlanService::revision($plan);
        $this->calendarStatuses = app(ShiftPlanService::class)->calendarStatuses($this->people, $this->date);
        $previous = collect($plan->assignments)->keyBy('user_id');
        $this->assignments = $this->people->map(function (User $person) use ($previous): array {
            $row = $previous->get($person->id, []);
            $working = ($this->calendarStatuses[$person->id] ?? 'unknown') === 'work';

            return [
                'user_id' => $person->id, 'name' => $person->name,
                'activities' => $working ? ShiftPlanService::activitiesFor($row) : [],
                'districts' => $working ? ($row['districts'] ?? []) : [],
                'note' => $working ? ($row['note'] ?? '') : '',
            ];
        })->all();
        $this->editing = true;
        $this->stage = 'setup';
        $this->activeIndex = null;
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

    public function startPlanning(): void
    {
        abort_unless($this->ready, 503);
        abort_if($this->published !== null && ! $this->editing, 409);
        $indices = $this->workingIndices;
        $first = collect($indices)->first(fn ($index) => $this->remainingFor($index) > 0) ?? ($indices[0] ?? null);
        if ($first === null) {
            $this->stage = 'review';
            $this->activeIndex = null;
            $this->dispatch('shift-scroll-top');
            return;
        }

        $this->goPerson($first);
    }

    public function goPerson(int $index): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(in_array($index, $this->workingIndices, true), 422);
        $this->resetValidation('person');
        $this->activeIndex = $index;
        $this->stage = 'questions';
        $this->dispatch('shift-scroll-top');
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
            $field = empty($row['activities']) ? 'activities' : 'districts';
            $message = $field === 'activities' ? 'Назначьте обязанности.' : (empty($row['districts']) ? 'Выберите районы дежурства.' : 'У района может быть только один дежурный.');
            $this->addError('person', $message);
            $this->dispatch('shift-invalid', field: $field);
            return;
        }

        $indices = $this->workingIndices;
        $position = array_search($index, $indices, true);
        if (isset($indices[$position + 1])) {
            $this->goPerson($indices[$position + 1]);
            return;
        }

        $unfinished = collect($indices)->first(fn ($candidate) => $this->remainingFor($candidate) > 0);
        if ($unfinished !== null) {
            $this->goPerson($unfinished);
            return;
        }

        $this->stage = 'review';
        $this->dispatch('shift-scroll-top');
    }

    public function previousStep(): void
    {
        $this->resetValidation('person');
        $indices = $this->workingIndices;
        if ($this->stage === 'review') {
            if ($indices) {
                $this->goPerson($this->activeIndex !== null && in_array($this->activeIndex, $indices, true) ? $this->activeIndex : $indices[count($indices) - 1]);
                return;
            }
        } elseif ($this->stage === 'questions') {
            $position = array_search($this->activeIndex, $indices, true);
            if ($position !== false && $position > 0) {
                $this->goPerson($indices[$position - 1]);
                return;
            }
        }
        $this->stage = 'setup';
        $this->activeIndex = null;
        $this->dispatch('shift-scroll-top');
    }

    public function toggleActivity(int $index, string $activity): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(isset($this->assignments[$index], ShiftPlanService::ACTIVITIES[$activity]), 422);
        abort_unless(($this->calendarStatuses[$this->assignments[$index]['user_id']] ?? 'unknown') === 'work', 403);
        $current = $this->assignments[$index]['activities'];
        $this->assignments[$index]['activities'] = in_array($activity, $current, true)
            ? array_values(array_diff($current, [$activity]))
            : [...$current, $activity];
        unset($this->districtOwners);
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

    public function publish(ShiftPlanService $service): void
    {
        abort_unless($this->ready, 503);
        abort_if($this->published !== null && ! $this->editing, 409);
        try {
            $service->publish(auth()->user(), $this->date, $this->assignments, $this->revision);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            if (ShiftPlan::query()->whereDate('date', $this->date)->exists()) {
                throw ValidationException::withMessages(['date' => 'План уже опубликован другим администратором. Обновите страницу.']);
            }
            throw $e;
        }
        $this->loadDay();
    }
};
?>

<x-slot:header><div class="hidden"></div></x-slot:header>

<div class="tris-request-form tris-shift-control min-h-full bg-[#F5F5F5] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif]" x-data="{}"
    x-on:shift-scroll-top.window="$el.closest('main')?.scrollTo({top: 0, behavior: 'instant'})"
    x-on:shift-invalid.window="const field = $event.detail.field; $nextTick(() => $el.querySelector('[data-shift-field=' + field + ']')?.scrollIntoView({block:'center',behavior:'smooth'}))"
    x-on:livewire:navigated.window="$el.closest('main')?.scrollTo({top: 0})">
    <form wire:submit="publish" class="mx-auto max-w-2xl space-y-4 px-5 pb-8 pt-[42px] sm:px-6">
        <header class="space-y-1">
            <h1 class="text-[32px] font-semibold leading-tight tracking-[-0.045em]">{{ $stage === 'review' && (!$this->published || $editing) ? 'Сводка' : 'Планирование смены' }}</h1>
            <p class="text-[15px] leading-5 text-[#777]">Завтра, {{ CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('j F · l') }}</p>
        </header>

        @php
            $pageErrors = collect($errors->getMessages())->except('person')->flatten()->all();
        @endphp
        @if($pageErrors)
            <div role="alert" class="space-y-1 rounded-[24px] bg-[#FFF1F0] p-4 text-[14px] text-[#C53B32]">
                @foreach($pageErrors as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        @if(!$this->ready)
            <p class="rounded-[24px] bg-white p-4 text-[14px] text-[#777]">Планирование смены пока недоступно.</p>
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')" />
        @elseif($this->published && !$editing)
            @php
                $plan = $this->published;
                $publishedPeople = $this->people->keyBy('id');
                $publishedRows = collect($plan->assignments);
                $publishedWorking = $publishedRows->filter(fn ($row) => ($row['calendar_status'] ?? (($row['duty'] ?? '') === 'off' ? 'off' : 'work')) === 'work');
            @endphp

            <div class="flex items-center justify-between px-1">
                <h2 class="text-[20px] font-semibold tracking-[-0.02em]">Состав смены</h2>
                <span class="flex items-center gap-1 text-[13px] text-[#417850]"><x-heroicon-o-check class="size-4" />Опубликовано</span>
            </div>

            @foreach([['Работают', $publishedWorking], ['Вне смены', $publishedRows->diffKeys($publishedWorking)]] as [$heading, $group])
                @continue($group->isEmpty())
                <section class="space-y-2" aria-label="{{ $heading }}">
                    <div class="flex items-center justify-between px-1">
                        <h2 class="text-[20px] font-semibold tracking-[-0.02em]">{{ $heading }}</h2>
                        <span class="text-[13px] tabular-nums text-[#777]">{{ $group->count() }}</span>
                    </div>
                    <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white px-1 py-1">
                        @foreach($group as $row)
                            @php
                                $person = $publishedPeople->get($row['user_id']);
                                $status = $row['calendar_status'] ?? (($row['duty'] ?? '') === 'off' ? 'off' : 'work');
                                $activities = ShiftPlanService::activitiesFor($row);
                                $zones = array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts'] ?? []);
                            @endphp
                            <article wire:key="shift-published-{{ $row['user_id'] }}" class="px-3 py-3">
                                <div class="flex min-h-[48px] items-center gap-3">
                                    @if($person)<x-mobile.user-avatar :employee="$person" :status="$status" />@else<span class="grid size-12 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777]"><x-heroicon-o-user class="size-6" /></span>@endif
                                    <div class="min-w-0 flex-1">
                                        <p class="break-words text-[16px] font-semibold leading-snug">{{ $row['name'] }}</p>
                                        <p class="mt-0.5 text-[13px] leading-5 text-[#777]">{{ $status === 'work' ? 'В смене' : StaffDirectory::statusLabel($status) }}</p>
                                    </div>
                                </div>
                                @if($activities)
                                    <div class="mt-3 flex flex-wrap gap-1.5">
                                        @foreach($activities as $activity)
                                            <span class="rounded-full bg-[#F0F0F0] px-3 py-1.5 text-[13px] font-medium">{{ ShiftPlanService::ACTIVITIES[$activity] ?? $activity }}</span>
                                        @endforeach
                                    </div>
                                @endif
                                @if($zones)
                                    <p class="mt-2 flex items-start gap-2 text-[13px] leading-5 text-[#777]"><x-heroicon-o-map-pin class="mt-0.5 size-4 shrink-0" /><span>{{ count($zones) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' · ', $zones) }}</span></p>
                                @endif
                                @if(filled($row['note'] ?? null))<p class="mt-2 whitespace-pre-wrap break-words rounded-[16px] bg-[#F5F5F5] px-3 py-2 text-[14px] leading-5">{{ $row['note'] }}</p>@endif
                            </article>
                        @endforeach
                    </div>
                </section>
            @endforeach

            <button type="button" wire:key="shift-copy-{{ ShiftPlanService::revision($plan) }}" x-data="{copied:false}" x-on:click="try { await navigator.clipboard.writeText(@js(ShiftPlanService::formatTelegram($date, $plan->assignments))); copied=true } catch { copied=false }" class="tris-mobile-press flex min-h-14 w-full items-center gap-3 rounded-[22px] bg-white px-4 text-left">
                <span class="grid size-10 shrink-0 place-items-center rounded-full bg-[#F5F5F5]"><x-heroicon-o-document-duplicate class="size-5" /></span>
                <span class="min-w-0 flex-1 text-[15px] font-medium" x-text="copied?'Скопировано':'Копировать для Telegram'"></span>
                <x-heroicon-o-chevron-right class="size-4 text-[#999]" />
            </button>
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')">
                <button type="button" wire:click="editPlan" class="tris-action-primary"><x-heroicon-o-pencil-square class="size-5" />Изменить план</button>
            </x-mobile.page-action-bar>
        @else
            @php
                $peopleById = $this->people->keyBy('id');
                $working = collect($assignments)->filter(fn ($row) => ($calendarStatuses[$row['user_id']] ?? 'unknown') === 'work');
                $absent = collect($assignments)->filter(fn ($row) => !in_array($calendarStatuses[$row['user_id']] ?? 'unknown', ['work', 'unknown'], true));
                $unknown = collect($assignments)->filter(fn ($row) => ($calendarStatuses[$row['user_id']] ?? 'unknown') === 'unknown');
            @endphp

            @if($stage === 'questions' && $activeIndex !== null && $working->has($activeIndex))
                @php
                    $row = $working->get($activeIndex);
                    $person = $peopleById->get($row['user_id']);
                    $activities = $row['activities'];
                    $conflicts = array_filter($row['districts'], fn ($district) => in_array('duty', $activities, true) && count($this->districtOwners[$district] ?? []) > 1);
                    $missingActivities = empty($activities);
                @endphp
                <section class="sticky top-0 z-20 -mx-5 bg-[#F5F5F5] pb-3 pt-2 sm:-mx-6" aria-label="Навигация по сотрудникам">
                    <nav class="flex gap-1.5 overflow-x-auto overscroll-x-contain px-5 pb-1 [scrollbar-width:none] sm:px-6" data-no-page-swipe
                        x-data="{}" x-init="$nextTick(() => $el.querySelector('[aria-current=step]')?.scrollIntoView({block:'nearest',inline:'nearest'}))"
                        wire:key="shift-tabs-{{ $activeIndex }}">
                        @foreach($working as $index => $staff)
                            <button type="button" wire:click="goPerson({{ $index }})" class="flex min-h-10 shrink-0 items-center gap-2 whitespace-nowrap rounded-full px-3.5 py-2 text-[14px] font-medium {{ $activeIndex === $index ? 'bg-[#2A1F1A] text-white' : 'bg-white text-[#2A1F1A]' }}" aria-current="{{ $activeIndex === $index ? 'step' : 'false' }}">
                                <span>{{ $staff['name'] }}</span>
                                <span class="text-[12px] tabular-nums {{ $activeIndex === $index ? 'text-white/65' : 'text-[#777]' }}">{{ $this->remainingFor($index) }}</span>
                            </button>
                        @endforeach
                    </nav>
                </section>

                <div wire:key="shift-editor-{{ $row['user_id'] }}" class="space-y-4">
                    <div class="flex items-center gap-3 px-1">
                        @if($person)<x-mobile.user-avatar :employee="$person" status="work" />@endif
                        <h2 class="min-w-0 break-words text-[20px] font-semibold leading-[1.3] tracking-[-0.02em]">{{ $row['name'] }}</h2>
                    </div>

                    <article data-shift-field="activities" class="scroll-mt-24 rounded-[24px] bg-white px-3.5 py-3 {{ $errors->has('person') && $missingActivities ? 'ring-2 ring-inset ring-[#C53B32]' : '' }}">
                        <h3 class="px-1 text-[16px] font-semibold leading-[1.4] tracking-[-0.02em]">Обязанности</h3>
                        @if($errors->has('person') && $missingActivities)<p role="alert" class="mt-2 px-1 text-[13px] font-medium text-[#C53B32]">{{ $errors->first('person') }}</p>@endif
                        <div class="mt-3 grid gap-1">
                            @foreach(ShiftPlanService::ACTIVITIES as $key => $label)
                                @php
                                    $chosen = in_array($key, $activities, true);
                                @endphp
                                <button type="button" wire:click="toggleActivity({{ $activeIndex }}, '{{ $key }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-left text-[15px] font-medium leading-[1.4] {{ $chosen ? 'bg-[#E4E4E4]' : 'bg-transparent' }}">
                                    <span class="min-w-0 flex-1 break-words">{{ $label }}</span>
                                    @if($chosen)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                </button>
                            @endforeach
                        </div>
                    </article>

                    @if(in_array('duty', $activities, true))
                        <article data-shift-field="districts" class="scroll-mt-24 rounded-[24px] bg-white px-3.5 py-3 {{ $errors->has('person') && !$missingActivities ? 'ring-2 ring-inset ring-[#C53B32]' : '' }}">
                            <div class="flex items-center justify-between gap-2 px-1">
                                <h3 class="text-[16px] font-semibold leading-[1.4] tracking-[-0.02em]">Районы дежурства</h3>
                                <button type="button" wire:click="toggleAllDistricts({{ $activeIndex }})" class="shrink-0 rounded-full bg-[#F5F5F5] px-3 py-2 text-[12px] font-medium">{{ count($row['districts']) === count(ScheduledControlTypes::DISTRICTS) ? 'Снять все' : 'Все зоны' }}</button>
                            </div>
                            @if($errors->has('person') && !$missingActivities)<p role="alert" class="mt-2 px-1 text-[13px] font-medium text-[#C53B32]">{{ $errors->first('person') }}</p>@endif
                            <div class="mt-3 grid gap-1">
                                @foreach(ScheduledControlTypes::DISTRICTS as $key => $label)
                                    @php
                                        $chosen = in_array($key, $row['districts'], true);
                                        $overlap = $chosen && count($this->districtOwners[$key] ?? []) > 1;
                                        $otherNames = $working->filter(fn ($other) => $other['user_id'] !== $row['user_id'] && in_array($other['user_id'], $this->districtOwners[$key] ?? [], true))->pluck('name')->implode(', ');
                                    @endphp
                                    <button type="button" wire:click="toggleDistrict({{ $activeIndex }}, '{{ $key }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="flex min-h-12 items-center gap-3 rounded-[15px] px-2.5 py-3 text-left text-[15px] font-medium leading-[1.4] {{ $overlap ? 'bg-[#FFF1F0] text-[#C53B32]' : ($chosen ? 'bg-[#E4E4E4]' : 'bg-transparent') }}">
                                        <span class="min-w-0 flex-1 break-words">{{ $label }}@if($otherNames)<span class="mt-1 block text-[12px] font-normal text-[#777]">Назначен: {{ $otherNames }}</span>@endif</span>
                                        @if($overlap)<x-heroicon-o-exclamation-circle class="size-5 shrink-0" />@elseif($chosen)<x-heroicon-o-check class="size-5 shrink-0" />@endif
                                    </button>
                                @endforeach
                            </div>
                        </article>
                    @endif

                    <article class="rounded-[24px] bg-white px-3.5 py-3">
                        <label for="shift-note-{{ $row['user_id'] }}" class="block px-1 text-[16px] font-semibold leading-[1.4] tracking-[-0.02em]">Дополнительная информация</label>
                        <textarea id="shift-note-{{ $row['user_id'] }}" wire:model="assignments.{{ $activeIndex }}.note" maxlength="300" rows="3" placeholder="Написать комментарий…" class="mt-2 block w-full resize-none rounded-none border-0 bg-transparent px-1 py-3 text-[16px] leading-5 outline-none placeholder:text-[#858585] focus:border-0 focus:ring-0" style="box-shadow:none"></textarea>
                    </article>
                </div>

                <div class="tris-page-actions tris-shift-actions" data-tris-page-actions>
                    <div class="tris-page-actions-inner">
                        <button type="button" wire:click="previousStep" class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></button>
                        <div class="tris-page-actions-content">
                            <button type="button" wire:click="nextPerson" wire:loading.attr="disabled" class="tris-action-primary" @if($this->remainingFor($activeIndex)) style="background:#E4E4E4;color:#777" @endif>Далее</button>
                        </div>
                    </div>
                </div>
            @else
                @foreach([['Работают', $working], ['Отсутствуют', $absent], ['График не подтверждён', $unknown]] as [$heading, $group])
                    @continue($group->isEmpty())
                    <section class="space-y-2" aria-label="{{ $heading }}">
                        <div class="flex items-center justify-between px-1">
                            <h2 class="text-[20px] font-semibold tracking-[-0.02em]">{{ $heading }}</h2>
                            <span class="text-[13px] tabular-nums text-[#777]">{{ $group->count() }}</span>
                        </div>
                        <div class="divide-y divide-[#EEEEEE] rounded-[24px] bg-white p-1">
                            @foreach($group as $index => $row)
                                @php
                                    $person = $peopleById->get($row['user_id']);
                                    $status = $calendarStatuses[$row['user_id']] ?? 'unknown';
                                    $zones = in_array('duty', $row['activities'], true) ? array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts']) : [];
                                @endphp
                                @if($status === 'work')
                                    <button type="button" wire:key="shift-person-{{ $row['user_id'] }}" wire:click="goPerson({{ $index }})" class="flex min-h-[80px] w-full items-center gap-3 rounded-[18px] px-3 py-3 text-left">
                                        @if($person)<x-mobile.user-avatar :employee="$person" :status="$status" />@endif
                                        <span class="min-w-0 flex-1">
                                            <span class="block break-words text-[15px] font-medium">{{ $row['name'] }}</span>
                                            <span class="mt-1 block break-words text-[13px] leading-5 {{ $this->remainingFor($index) ? 'text-[#A46F37]' : 'text-[#777]' }}">{{ $row['activities'] ? ShiftPlanService::assignmentTitle($row) : 'Назначить обязанности' }}@if($zones) · {{ count($zones) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' · ', $zones) }}@endif</span>
                                            @if(filled($row['note']))<span class="mt-1 block break-words text-[13px] text-[#777]">{{ $row['note'] }}</span>@endif
                                        </span>
                                        @if(!$this->remainingFor($index))<x-heroicon-o-check class="size-5 shrink-0 text-[#417850]" />@endif
                                        <x-heroicon-o-chevron-right class="size-[18px] shrink-0 text-[#999]" />
                                    </button>
                                @else
                                    <div wire:key="shift-person-{{ $row['user_id'] }}" class="flex min-h-[80px] items-center gap-3 px-3 py-3">
                                        @if($person)<x-mobile.user-avatar :employee="$person" :status="$status" />@endif
                                        <div class="min-w-0 flex-1">
                                            <p class="break-words text-[15px] font-medium">{{ $row['name'] }}</p>
                                            <p class="mt-1 text-[13px] leading-5 text-[#777]">{{ StaffDirectory::statusLabel($status) }}</p>
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </section>
                @endforeach

                @if($stage === 'review')
                    <div class="tris-page-actions tris-shift-actions" data-tris-page-actions>
                        <div class="tris-page-actions-inner">
                            <button type="button" wire:click="previousStep" class="tris-action-back" aria-label="Назад"><x-heroicon-o-arrow-left class="size-5" /></button>
                            <div class="tris-page-actions-content">
                                <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" wire:target="publish" wire:confirm="{{ $editing ? 'Сохранить изменения плана?' : 'Опубликовать план на завтра?' }}">
                                    <span wire:loading.remove wire:target="publish">{{ $editing ? 'Сохранить' : 'Опубликовать план' }}</span>
                                    <span wire:loading wire:target="publish">Сохраняем…</span>
                                </button>
                            </div>
                        </div>
                    </div>
                @else
                    @if($editing)
                        <button type="button" wire:click="cancelEdit" wire:confirm="Отменить несохранённые изменения?" class="w-full py-3 text-center text-[14px] text-[#777]">Отменить изменения</button>
                    @endif
                    <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')">
                        <button type="button" wire:click="startPlanning" wire:loading.attr="disabled" class="tris-action-primary">Далее</button>
                    </x-mobile.page-action-bar>
                @endif
            @endif
        @endif
    </form>
</div>
