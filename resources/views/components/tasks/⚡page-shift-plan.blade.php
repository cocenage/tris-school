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
        unset($this->published, $this->people);
        $this->editing = false;
        $this->revision = null;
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
    }

    public function cancelEdit(): void
    {
        $this->loadDay();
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
    }

    public function toggleAllDistricts(int $index): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        abort_unless(isset($this->assignments[$index]), 422);
        abort_unless(($this->calendarStatuses[$this->assignments[$index]['user_id']] ?? 'unknown') === 'work', 403);
        $all = array_keys(ScheduledControlTypes::DISTRICTS);
        $this->assignments[$index]['districts'] = count($this->assignments[$index]['districts']) === count($all) ? [] : $all;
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

<div class="tris-request-form min-h-full bg-[#F5F5F5] px-5 pb-[calc(112px+env(safe-area-inset-bottom))] pt-[42px] text-[#2A1F1A] [font-family:Manrope,Akt,sans-serif] sm:px-6" x-data="{}">
    <form wire:submit="publish" class="mx-auto max-w-2xl space-y-4">
        <header class="space-y-1">
            <h1 class="text-[32px] font-semibold leading-tight tracking-[-0.045em]">Планирование смены</h1>
            <p class="text-[15px] leading-5 text-[#777]">Завтра, {{ CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('j F · l') }}</p>
        </header>

        @if($errors->any())
            <div role="alert" class="space-y-1 rounded-[24px] bg-[#FFF1F0] p-4 text-[14px] text-[#C53B32]">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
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

            <section class="rounded-[24px] bg-white p-4" aria-label="Состав смены">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[12px] font-medium text-[#777]">Состав смены</span>
                    <span class="inline-flex items-center gap-1 text-[12px] font-medium text-[#417850]"><x-heroicon-o-check-circle class="size-4" />Опубликовано</span>
                </div>
                <div class="mt-2 grid grid-cols-2 divide-x divide-[#EEEEEE]">
                    <div class="pr-3">
                        <p class="text-[30px] font-semibold leading-tight tracking-[-0.045em] tabular-nums">{{ $publishedWorking->count() }}</p>
                        <p class="text-[13px] text-[#777]">Работают</p>
                    </div>
                    <div class="pl-4">
                        <p class="text-[30px] font-semibold leading-tight tracking-[-0.045em] tabular-nums">{{ $publishedRows->count() - $publishedWorking->count() }}</p>
                        <p class="text-[13px] text-[#777]">Вне смены</p>
                    </div>
                </div>
            </section>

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
                $isAssigned = fn ($row) => !empty($row['activities']) && (!in_array('duty', $row['activities'], true) || !empty($row['districts']));
                $assigned = $working->filter($isAssigned)->count();
                $firstOpen = $working->reject($isAssigned)->keys()->first() ?? $working->keys()->first();
                $districtOwners = [];
                foreach ($working as $row) {
                    if (in_array('duty', $row['activities'], true)) {
                        foreach ($row['districts'] as $district) {
                            $districtOwners[$district][] = $row['user_id'];
                        }
                    }
                }
            @endphp
            <section class="rounded-[24px] bg-white p-4" aria-label="Готовность плана">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-[12px] font-medium text-[#777]">Назначены обязанности</p>
                    <p class="text-[12px] font-medium {{ $working->isNotEmpty() && $assigned === $working->count() ? 'text-[#417850]' : 'text-[#777]' }}">{{ $editing ? 'Редактирование' : 'Новый план' }}</p>
                </div>
                <div class="mt-2 flex items-end justify-between gap-3">
                    <p class="text-[32px] font-semibold leading-none tracking-[-0.045em] tabular-nums">{{ $assigned }}<span class="text-[20px] font-medium text-[#999]"> / {{ $working->count() }}</span></p>
                    <p class="pb-0.5 text-[13px] text-[#777]">{{ $absent->count() }} отсутствуют · {{ $unknown->count() }} не подтверждены</p>
                </div>
                <div class="mt-4 h-1.5 overflow-hidden rounded-full bg-[#EEEEEE]" role="progressbar" aria-label="Назначены обязанности" aria-valuemin="0" aria-valuemax="{{ max(1, $working->count()) }}" aria-valuenow="{{ $assigned }}">
                    <div class="h-full rounded-full bg-[#2A1F1A] transition-[width] duration-300" style="width: {{ $working->isEmpty() ? 0 : round(100 * $assigned / $working->count()) }}%"></div>
                </div>
            </section>

            @if($working->isNotEmpty())
                <section class="space-y-3" aria-label="Работают">
                    <div class="flex items-center justify-between px-1">
                        <h2 class="text-[20px] font-semibold tracking-[-0.02em]">Работают</h2>
                        <span class="text-[13px] tabular-nums text-[#777]">{{ $working->count() }}</span>
                    </div>
                    @foreach($working as $index => $row)
                        @php
                            $person = $peopleById->get($row['user_id']);
                            $activities = $row['activities'];
                            $ready = $isAssigned($row);
                            $zones = in_array('duty', $activities, true) ? array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts']) : [];
                            $conflicts = array_filter($row['districts'], fn ($district) => in_array('duty', $activities, true) && count($districtOwners[$district] ?? []) > 1);
                        @endphp
                        <article wire:key="shift-person-{{ $row['user_id'] }}" x-data="{ expanded: @js($index === $firstOpen) }" class="rounded-[24px] bg-white p-1">
                            <button type="button" @click="expanded = !expanded" :aria-expanded="expanded.toString()" class="tris-mobile-press flex min-h-[80px] w-full items-center gap-3 rounded-[18px] px-3 py-3 text-left" aria-controls="shift-person-fields-{{ $row['user_id'] }}">
                                @if($person)<x-mobile.user-avatar :employee="$person" status="work" />@else<span class="grid size-12 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777]"><x-heroicon-o-user class="size-6" /></span>@endif
                                <span class="min-w-0 flex-1">
                                    <span class="block break-words text-[16px] font-semibold leading-snug">{{ $row['name'] }}</span>
                                    <span class="mt-1 block break-words text-[13px] leading-5 {{ $ready && !$conflicts ? 'text-[#777]' : 'text-[#A46F37]' }}">{{ $conflicts ? 'Проверьте районы дежурства' : ($ready ? ShiftPlanService::assignmentTitle($row) : ($activities ? 'Выбрать районы' : 'Назначить обязанности')) }}@if($zones) · {{ count($zones) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' · ', $zones) }}@endif</span>
                                </span>
                                @if($ready && !$conflicts)<x-heroicon-o-check-circle class="size-5 shrink-0 text-[#417850]" />@endif
                                <x-heroicon-o-chevron-down class="size-[18px] shrink-0 text-[#999] transition-transform" x-bind:class="expanded && 'rotate-180'" />
                            </button>
                            <div id="shift-person-fields-{{ $row['user_id'] }}" x-show="expanded" @if($index !== $firstOpen) style="display: none" @endif>
                                <div class="mx-3 h-px bg-[#EEEEEE]"></div>
                                <div class="space-y-4 p-3">
                                    <fieldset class="min-w-0">
                                        <legend class="mb-2 text-[14px] font-medium text-[#777]">Обязанности</legend>
                                        <div class="flex flex-wrap gap-1.5">
                                            @foreach(ShiftPlanService::ACTIVITIES as $key => $label)
                                                @php
                                                    $chosen = in_array($key, $activities, true);
                                                @endphp
                                                <button type="button" wire:click="toggleActivity({{ $index }}, '{{ $key }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}" @class(['tris-mobile-press inline-flex min-h-11 items-center gap-1.5 rounded-full px-3.5 py-2 text-[14px] font-medium leading-snug', 'bg-[#2A1F1A] text-white' => $chosen, 'bg-[#F5F5F5] text-[#666]' => !$chosen])>
                                                    @if($chosen)<x-heroicon-o-check class="size-4 shrink-0" />@endif
                                                    {{ $label }}
                                                </button>
                                            @endforeach
                                        </div>
                                    </fieldset>
                                    @if(in_array('duty', $activities, true))
                                        <div class="h-px bg-[#EEEEEE]"></div>
                                        <fieldset class="min-w-0">
                                            <legend class="sr-only">Районы дежурства</legend>
                                            <div class="mb-2 flex items-center justify-between gap-2">
                                                <p class="text-[14px] font-medium text-[#777]">Районы дежурства</p>
                                                <button type="button" wire:click="toggleAllDistricts({{ $index }})" class="min-h-8 rounded-full bg-[#F5F5F5] px-3 text-[12px] font-medium">{{ count($row['districts']) === count(ScheduledControlTypes::DISTRICTS) ? 'Снять все' : 'Все зоны' }}</button>
                                            </div>
                                            <div class="flex flex-wrap gap-1.5">
                                                @foreach(ScheduledControlTypes::DISTRICTS as $key => $label)
                                                    @php
                                                        $chosen = in_array($key, $row['districts'], true);
                                                        $overlap = $chosen && count($districtOwners[$key] ?? []) > 1;
                                                    @endphp
                                                    <button type="button" wire:click="toggleDistrict({{ $index }}, '{{ $key }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}" @class(['tris-mobile-press inline-flex min-h-11 items-center gap-1.5 rounded-full px-3.5 py-2 text-[14px] font-medium', 'bg-[#2A1F1A] text-white' => $chosen && !$overlap, 'bg-[#FFF1F0] text-[#C53B32] ring-1 ring-inset ring-[#C53B32]' => $overlap, 'bg-[#F5F5F5] text-[#666]' => !$chosen])>
                                                        @if($overlap)<x-heroicon-o-exclamation-circle class="size-4 shrink-0" />@elseif($chosen)<x-heroicon-o-check class="size-4 shrink-0" />@endif
                                                        {{ $label }}
                                                    </button>
                                                @endforeach
                                            </div>
                                            @if($conflicts)<p class="mt-2 text-[12px] text-[#C53B32]">У района может быть только один дежурный.</p>@endif
                                        </fieldset>
                                    @endif
                                    <div class="h-px bg-[#EEEEEE]"></div>
                                    <label class="block space-y-1">
                                        <span class="block text-[12px] leading-5 text-[#777]">Дополнительная информация</span>
                                        <textarea wire:model.live.debounce.300ms="assignments.{{ $index }}.note" maxlength="300" rows="3" placeholder="Написать комментарий" class="w-full resize-none border-0 bg-transparent p-0 text-[15px] leading-6 placeholder:text-[#999] focus:ring-0"></textarea>
                                    </label>
                                    <button type="button" @click="expanded = false" class="tris-mobile-press flex min-h-11 w-full items-center justify-center rounded-full bg-[#F5F5F5] text-[14px] font-semibold">Готово</button>
                                </div>
                            </div>
                            @if(filled($row['note']))
                                <p x-show="!expanded" class="mx-3 mb-3 break-words whitespace-pre-wrap rounded-[16px] bg-[#F5F5F5] px-3 py-2 text-[13px] leading-5 text-[#777]">{{ $row['note'] }}</p>
                            @endif
                        </article>
                    @endforeach
                </section>
            @endif

            @foreach([['Отсутствуют', $absent], ['График не подтверждён', $unknown]] as [$heading, $group])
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
                            @endphp
                            <div wire:key="shift-person-{{ $row['user_id'] }}" class="flex min-h-[80px] items-center gap-3 px-3 py-3">
                                @if($person)<x-mobile.user-avatar :employee="$person" :status="$status" />@else<span class="grid size-12 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777]"><x-heroicon-o-user class="size-6" /></span>@endif
                                <div class="min-w-0 flex-1">
                                    <p class="break-words text-[16px] font-medium">{{ $row['name'] }}</p>
                                    <p class="mt-1 text-[13px] leading-5 text-[#777]">{{ StaffDirectory::statusLabel($status) }}</p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach

            @if($editing)
                <button type="button" wire:click="cancelEdit" wire:confirm="Отменить несохранённые изменения?" class="tris-mobile-press min-h-11 w-full rounded-full bg-white px-4 text-center text-[14px] text-[#777]">Отменить изменения</button>
            @endif
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')">
                <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" wire:target="publish" wire:confirm="{{ $editing ? 'Сохранить изменения плана?' : 'Опубликовать план на завтра?' }}">
                    <span wire:loading.remove wire:target="publish">{{ $editing ? 'Сохранить' : 'Опубликовать план' }}</span>
                    <span wire:loading wire:target="publish">Сохраняем…</span>
                </button>
            </x-mobile.page-action-bar>
        @endif
    </form>
</div>
