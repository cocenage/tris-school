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
    public array $tasks = [];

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
        $this->tasks = [];
        $this->editing = false;
        $this->revision = null;
        if ($this->published) {
            $this->assignments = $this->published->assignments;
            $this->tasks = $this->published->tasks;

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
        $this->tasks = array_values($plan->tasks);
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

    public function addTask(): ?int
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        if (count($this->tasks) < 40) {
            $this->tasks[] = ['title' => '', 'time' => '', 'assignees' => []];

            return array_key_last($this->tasks);
        }

        return null;
    }

    public function removeTask(int $index): void
    {
        abort_if($this->published !== null && ! $this->editing, 409);
        if (isset($this->tasks[$index])) {
            array_splice($this->tasks, $index, 1);
        }
    }

    public function publish(ShiftPlanService $service): void
    {
        abort_unless($this->ready, 503);
        abort_if($this->published !== null && ! $this->editing, 409);
        try {
            $service->publish(auth()->user(), $this->date, $this->assignments, $this->tasks, $this->revision);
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

<div class="tris-request-form min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]" x-data="{}">
    <form wire:submit="publish" class="mx-auto max-w-[640px] space-y-6">
        <header class="space-y-2">
            <x-mobile.page-header title="Планирование смены" />
            <p class="text-[15px] leading-5 text-[#777777]">Завтра, {{ CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('j F · l') }}</p>
        </header>

        @if($errors->any())
            <div role="alert" class="space-y-1 rounded-[24px] bg-white p-4 text-[14px] text-[#A83C3C]">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        @if(!$this->ready)
            <p class="rounded-[24px] bg-white p-4 text-[14px] text-[#777777]">Планирование смены пока недоступно.</p>
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')" />
        @elseif($this->published && !$editing)
            @php
                $plan = $this->published;
                $names = collect($plan->assignments)->pluck('name', 'user_id');
                $publishedPeople = $this->people->keyBy('id');
            @endphp
            <section class="space-y-3">
                <div class="flex items-center justify-between gap-2 px-1">
                    <h2 class="text-[14px] font-medium text-[#777777]">Состав смены</h2>
                    <span class="flex items-center gap-1 text-[12px] text-[#417850]"><x-heroicon-o-check-circle class="size-4"/>Опубликовано</span>
                </div>
                <div class="overflow-hidden rounded-[24px] bg-white">
                    <table class="w-full table-fixed border-collapse text-left">
                        <thead class="border-b border-[#EAEAEA] text-[12px] font-medium text-[#777777]">
                            <tr><th scope="col" class="w-[43%] px-4 py-3 font-medium">Сотрудник</th><th scope="col" class="py-3 pr-4 font-medium">Обязанности</th></tr>
                        </thead>
                        <tbody class="divide-y divide-[#EAEAEA]">
                            @foreach($plan->assignments as $row)
                                @php
                                    $person = $publishedPeople->get($row['user_id']);
                                    $status = $row['calendar_status'] ?? (($row['duty'] ?? '') === 'off' ? 'off' : 'work');
                                    $zones = array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts'] ?? []);
                                @endphp
                                <tr>
                                    <td class="px-4 py-3 align-top">
                                        <div class="flex items-center gap-2">
                                            @if($person)<x-mobile.user-avatar :employee="$person" :status="$status" class="!size-8" />@endif
                                            <span class="min-w-0 break-words text-[14px] font-medium leading-5">{{ $row['name'] }}</span>
                                        </div>
                                    </td>
                                    <td class="py-3 pr-4 align-top">
                                        <p @class(['break-words text-[14px] leading-5', 'text-[#777777]' => $status !== 'work', 'font-medium' => $status === 'work'])>{{ ShiftPlanService::assignmentTitle($row) }}</p>
                                        @if($zones)<p class="mt-1 break-words text-[13px] leading-5 text-[#777777]">{{ count($zones) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' + ', $zones) }}</p>@endif
                                        @if(filled($row['note'] ?? null))<p class="mt-1 break-words whitespace-pre-wrap text-[13px] leading-5 text-[#777777]">{{ $row['note'] }}</p>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
            @if(count($plan->tasks))
                <section class="space-y-3">
                    <h2 class="px-1 text-[14px] font-medium text-[#777777]">Поручения</h2>
                    <div class="divide-y divide-[#EAEAEA] rounded-[24px] bg-white px-4">
                        @foreach(collect($plan->tasks)->sortBy(fn ($task) => $task['time'] ?: '99:99') as $task)
                            <div class="flex items-start gap-3 py-4">
                                <x-mobile.dock-icon name="clipboard"/>
                                <div class="min-w-0 flex-1">
                                    <p class="break-words text-[15px] font-medium leading-5">{{ $task['title'] }}</p>
                                    <p class="mt-1 break-words text-[13px] leading-5 text-[#777777]">{{ collect($task['assignees'])->map(fn ($id) => $names->get($id))->filter()->implode(', ') }}</p>
                                </div>
                                @if(filled($task['time']))<span class="shrink-0 text-[13px] tabular-nums text-[#777777]">{{ $task['time'] }}</span>@endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
            <button type="button" wire:key="shift-copy-{{ ShiftPlanService::revision($plan) }}" x-data="{copied:false}" x-on:click="try { await navigator.clipboard.writeText(@js($plan->telegram_text)); copied=true } catch { copied=false }" class="tris-action-primary tris-mobile-press w-full"><x-heroicon-o-document-duplicate class="size-5"/><span x-text="copied?'Скопировано':'Копировать для Telegram'"></span></button>
            <x-mobile.page-action-bar class="tris-shift-actions" :back="route('page-home')">
                <button type="button" wire:click="editPlan" class="tris-action-primary"><x-heroicon-o-pencil-square class="size-5"/>Изменить план</button>
            </x-mobile.page-action-bar>
        @else
            @php
                $peopleById = $this->people->keyBy('id');
                $working = collect($assignments)->filter(fn ($row) => ($calendarStatuses[$row['user_id']] ?? 'unknown') === 'work');
                $absent = collect($assignments)->filter(fn ($row) => !in_array($calendarStatuses[$row['user_id']] ?? 'unknown', ['work', 'unknown'], true));
                $unknown = collect($assignments)->filter(fn ($row) => ($calendarStatuses[$row['user_id']] ?? 'unknown') === 'unknown');
            @endphp
            @foreach([['Работают', $working], ['Отсутствуют', $absent], ['График не подтверждён', $unknown]] as [$heading, $group])
                @continue($group->isEmpty())
                <section class="space-y-3">
                    <div class="flex items-baseline justify-between gap-2 px-1">
                        <h2 class="text-[14px] font-medium text-[#777777]">{{ $heading }}</h2>
                        <span class="text-[13px] tabular-nums text-[#777777]">{{ $group->count() }}</span>
                    </div>
                    <div class="divide-y divide-[#EAEAEA] rounded-[24px] bg-white px-4">
                        @foreach($group as $index => $row)
                            @php
                                $person = $peopleById->get($row['user_id']);
                                $status = $calendarStatuses[$row['user_id']] ?? 'unknown';
                                $activities = $row['activities'];
                                $zones = in_array('duty', $activities, true) ? array_map(fn ($key) => ScheduledControlTypes::DISTRICTS[$key] ?? $key, $row['districts']) : [];
                            @endphp
                            @if($status === 'work')
                                <button type="button" wire:key="shift-person-{{ $row['user_id'] }}" data-sheet-open="tris-sheet-shiftPerson{{ $index }}" aria-haspopup="dialog" class="tris-mobile-press flex min-h-[76px] w-full items-center gap-3 py-3 text-left">
                                    @if($person)<x-mobile.user-avatar :employee="$person" :status="$status" />@endif
                                    <span class="min-w-0 flex-1">
                                        <span class="block break-words text-[16px] font-semibold leading-[22px]">{{ $row['name'] }}</span>
                                        <span class="mt-1 block break-words text-[14px] leading-5 text-[#777777]">{{ $activities ? ShiftPlanService::assignmentTitle($row) : 'Назначить обязанности' }}@if($zones) · {{ count($zones) === count(ScheduledControlTypes::DISTRICTS) ? 'Все зоны' : implode(' + ', $zones) }}@endif</span>
                                        @if(filled($row['note']))<span class="mt-1 block break-words text-[13px] leading-5 text-[#777777]">{{ $row['note'] }}</span>@endif
                                    </span>
                                    <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]"/>
                                </button>
                            @else
                                <div wire:key="shift-person-{{ $row['user_id'] }}" class="flex min-h-[76px] items-center gap-3 py-3">
                                    @if($person)<x-mobile.user-avatar :employee="$person" :status="$status" />@endif
                                    <div class="min-w-0 flex-1">
                                        <p class="break-words text-[16px] font-medium">{{ $row['name'] }}</p>
                                        <p class="mt-1 text-[14px] leading-5 text-[#777777]">{{ StaffDirectory::statusLabel($status) }}</p>
                                    </div>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </section>
            @endforeach

            @foreach($working as $index => $row)
                <x-mobile.bottom-sheet :title="$row['name']" :ref="'shiftPerson'.$index" compact-typography wire:ignore.self wire:key="shift-person-sheet-{{ $row['user_id'] }}">
                    <div class="space-y-5 pt-2">
                        <div>
                            <p class="mb-2 text-[13px] font-medium text-[#777777]">Обязанности</p>
                            <div class="flex flex-wrap gap-[5px]">
                                @foreach(ShiftPlanService::ACTIVITIES as $key => $label)
                                    <button type="button" wire:click="toggleActivity({{ $index }}, '{{ $key }}')" aria-pressed="{{ in_array($key, $row['activities'], true) ? 'true' : 'false' }}" @class(['tris-mobile-press inline-flex h-9 items-center rounded-full px-[14px] text-[14px] font-medium leading-none', 'bg-[#2A1F1A] text-white' => in_array($key, $row['activities'], true), 'bg-[#EAEAEA] text-[#666666]' => !in_array($key, $row['activities'], true)])>{{ $label }}</button>
                                @endforeach
                            </div>
                        </div>
                        @if(in_array('duty', $row['activities'], true))
                            <div>
                                <div class="mb-2 flex items-center justify-between gap-2">
                                    <p class="text-[13px] font-medium text-[#777777]">Районы дежурства</p>
                                    <button type="button" wire:click="toggleAllDistricts({{ $index }})" class="text-[13px] font-medium">{{ count($row['districts']) === count(ScheduledControlTypes::DISTRICTS) ? 'Снять все' : 'Все зоны' }}</button>
                                </div>
                                <div class="flex flex-wrap gap-[5px]">
                                    @foreach(ScheduledControlTypes::DISTRICTS as $key => $label)
                                        <button type="button" wire:click="toggleDistrict({{ $index }}, '{{ $key }}')" aria-pressed="{{ in_array($key, $row['districts'], true) ? 'true' : 'false' }}" @class(['tris-mobile-press inline-flex h-9 items-center rounded-full px-[14px] text-[14px] font-medium leading-none', 'bg-[#2A1F1A] text-white' => in_array($key, $row['districts'], true), 'bg-[#EAEAEA] text-[#666666]' => !in_array($key, $row['districts'], true)])>{{ $label }}</button>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                        <label class="block space-y-2">
                            <span class="text-[13px] font-medium text-[#777777]">Дополнительная информация</span>
                            <textarea wire:model.live.debounce.300ms="assignments.{{ $index }}.note" maxlength="300" rows="3" placeholder="Например, новые квартиры…" class="w-full resize-none rounded-[20px] border-0 bg-[#F5F5F5] p-4 text-[15px] leading-6"></textarea>
                        </label>
                    </div>
                    <x-slot:footer>
                        <button type="button" data-sheet-close class="tris-action-primary tris-mobile-press h-11 w-full">Готово</button>
                    </x-slot:footer>
                </x-mobile.bottom-sheet>
            @endforeach

            <section class="space-y-3">
                <div class="flex items-baseline justify-between gap-2 px-1">
                    <h2 class="text-[14px] font-medium text-[#777777]">Поручения</h2>
                    <span class="text-[13px] text-[#777777]">{{ count($tasks) }}</span>
                </div>
                <div class="divide-y divide-[#EAEAEA] rounded-[24px] bg-white px-4">
                    @foreach($tasks as $index => $task)
                        <button type="button" wire:key="shift-task-row-{{ $index }}" data-sheet-open="tris-sheet-shiftTask{{ $index }}" aria-haspopup="dialog" class="tris-mobile-press flex min-h-[72px] w-full items-center gap-3 py-3 text-left">
                            <x-mobile.dock-icon name="clipboard"/>
                            <span class="min-w-0 flex-1">
                                <span class="block break-words text-[16px] font-semibold">{{ filled($task['title']) ? $task['title'] : 'Новое поручение' }}</span>
                                <span class="mt-1 block break-words text-[14px] text-[#777777]">{{ collect($task['assignees'])->map(fn ($id) => $peopleById->get((int) $id)?->name)->filter()->implode(', ') ?: 'Назначить исполнителей' }}</span>
                            </span>
                            @if(filled($task['time']))<span class="text-[12px] text-[#777777]">{{ $task['time'] }}</span>@endif
                            <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999999]"/>
                        </button>
                    @endforeach
                    <button type="button" x-on:click="const index = await $wire.addTask(); if (index !== null) $nextTick(() => document.getElementById('tris-sheet-shiftTask'+index)?.dispatchEvent(new CustomEvent('tris-sheet-open', {bubbles:true})))" @disabled(count($tasks) >= 40) class="tris-mobile-press flex min-h-14 w-full items-center gap-3 py-3 text-left text-[15px] font-medium disabled:opacity-50"><x-heroicon-o-plus class="size-5"/>Добавить поручение</button>
                </div>
            </section>
            @foreach($tasks as $index => $task)
                <x-mobile.bottom-sheet title="Поручение" :ref="'shiftTask'.$index" compact-typography wire:ignore.self wire:key="shift-task-sheet-{{ $index }}">
                    <div class="space-y-5 pt-2">
                        <label class="block space-y-2">
                            <span class="text-[13px] font-medium text-[#777777]">Что нужно сделать?</span>
                            <textarea wire:model.live.debounce.300ms="tasks.{{ $index }}.title" maxlength="200" rows="2" class="w-full resize-none rounded-[20px] border-0 bg-[#F5F5F5] p-4 text-[15px]"></textarea>
                        </label>
                        <label class="flex items-center justify-between gap-3 text-[14px] text-[#777777]">Время<input type="time" wire:model.live="tasks.{{ $index }}.time" class="rounded-[12px] border-0 bg-[#F5F5F5] p-3 text-[#2A1F1A]"></label>
                        <div class="space-y-2">
                            <p class="text-[13px] font-medium text-[#777777]">Исполнители</p>
                            <div class="flex flex-wrap gap-[5px]">
                                @foreach($working as $person)
                                    <label class="tris-mobile-press inline-flex min-h-9 cursor-pointer items-center rounded-full bg-[#EAEAEA] px-[14px] py-2 text-[14px] text-[#666666] has-[:checked]:bg-[#2A1F1A] has-[:checked]:text-white focus-within:ring-2 focus-within:ring-[#999999]">
                                        <input type="checkbox" class="sr-only" wire:model.live="tasks.{{ $index }}.assignees" value="{{ $person['user_id'] }}">{{ $person['name'] }}
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        <button type="button" x-on:click="$el.closest('dialog').close(); $wire.removeTask({{ $index }})" class="text-[14px] text-[#A83C3C]">Удалить поручение</button>
                    </div>
                    <x-slot:footer>
                        <button type="button" data-sheet-close class="tris-action-primary tris-mobile-press h-11 w-full">Готово</button>
                    </x-slot:footer>
                </x-mobile.bottom-sheet>
            @endforeach

            @if($editing)
                <button type="button" wire:click="cancelEdit" wire:confirm="Отменить несохранённые изменения?" class="tris-mobile-press w-full py-3 text-center text-[14px] text-[#777777]">Отменить изменения</button>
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
