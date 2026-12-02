<?php

use App\Models\ShiftDuty;
use App\Models\ShiftPlan;
use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarService;
use App\Services\RolePreviewContext;
use App\Services\ShiftPlanService;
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
    public array $tasks = [];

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
        if ($this->published) {
            $this->assignments = $this->published->assignments;
            $this->tasks = $this->published->tasks;

            return;
        }

        $existing = ShiftDuty::query()->whereDate('date', $this->date)->get()->groupBy('user_id');
        $day = CarbonImmutable::parse($this->date, 'Europe/Rome');
        $projection = app(EmployeeWorkCalendarService::class)->forEmployees($this->people, $day, $day);
        $this->assignments = $this->people->map(function (User $person) use ($existing, $projection): array {
            $districts = $existing->get($person->id, collect())->pluck('district_key')->all();
            $state = $projection->get($person->id)?->get($this->date)['state'] ?? 'unknown_schedule';

            return [
                'user_id' => $person->id, 'name' => $person->name,
                'duty' => match (true) {
                    $districts !== [] => 'duty',
                    in_array($state, ['regular_day_off', 'approved_absence'], true) => 'off',
                    $state === 'planned_work' && $person->role === 'supervisor' => 'schedule',
                    default => '',
                },
                'districts' => $districts, 'note' => '',
            ];
        })->all();
    }

    public function addTask(): void
    {
        abort_if($this->published !== null, 409);
        if (count($this->tasks) < 40) {
            $this->tasks[] = ['title' => '', 'time' => '', 'assignees' => []];
        }
    }

    public function removeTask(int $index): void
    {
        abort_if($this->published !== null, 409);
        if (isset($this->tasks[$index])) {
            array_splice($this->tasks, $index, 1);
        }
    }

    public function publish(ShiftPlanService $service): void
    {
        abort_unless($this->ready, 503);
        abort_if($this->published !== null, 409);
        try {
            $service->publish(auth()->user(), $this->date, $this->assignments, $this->tasks);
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

<div class="tris-request-form min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]">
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
            <x-mobile.page-action-bar :back="route('page-home')" />
        @elseif($this->published)
            <section class="space-y-4 rounded-[24px] bg-white p-4">
                <div class="flex items-center gap-2 text-[#417850]"><x-mobile.dock-icon name="approved"/><span class="text-[15px] font-medium">План опубликован</span></div>
                <div class="whitespace-pre-wrap break-words text-[15px] leading-6">{{ $this->published->telegram_text }}</div>
                <p class="text-[13px] leading-5 text-[#777777]">Поручения уже доступны в Академии. Текст можно отправить в Telegram.</p>
            </section>
            <x-mobile.page-action-bar :back="route('page-home')">
                <button type="button" x-data="{copied:false}" x-on:click="try { await navigator.clipboard.writeText(@js($this->published->telegram_text)); copied=true } catch { copied=false }" class="tris-action-primary" x-text="copied?'Скопировано':'Скопировать для Telegram'"></button>
            </x-mobile.page-action-bar>
        @else
            <section class="space-y-3">
                <div class="flex items-baseline justify-between gap-2">
                    <h2 class="text-[16px] font-semibold">Обязанности</h2>
                    <span class="text-[13px] tabular-nums text-[#777777]">{{ collect($assignments)->filter(fn ($row) => $row['duty'] !== '')->count() }}/{{ count($assignments) }}</span>
                </div>
                <div class="divide-y divide-[#EAEAEA] rounded-[24px] bg-white px-4">
                    @foreach($assignments as $index => $row)
                        <div wire:key="shift-person-{{ $row['user_id'] }}" class="space-y-3 py-4">
                            <div class="flex items-center gap-3">
                                <div class="grid size-9 shrink-0 place-items-center rounded-full bg-[#EAEAEA] text-[13px] text-[#777777]">{{ mb_substr($row['name'], 0, 1) }}</div>
                                <span class="min-w-0 flex-1 break-words text-[16px] font-semibold">{{ $row['name'] }}</span>
                                @if($row['duty'] === '')<span class="text-[12px] text-[#777777]">Не выбрано</span>@endif
                            </div>
                            <div role="group" aria-label="Обязанности: {{ $row['name'] }}" class="flex flex-wrap gap-[5px]">
                                @foreach(ShiftPlanService::DUTIES as $key => $label)
                                    <label class="tris-mobile-press relative inline-flex min-h-9 cursor-pointer items-center rounded-full bg-[#EAEAEA] px-3 py-2 text-[13px] font-medium leading-5 text-[#666666] has-[:checked]:bg-[#2A1F1A] has-[:checked]:text-white focus-within:ring-2 focus-within:ring-[#999999]">
                                        <input type="radio" class="sr-only" wire:model.live="assignments.{{ $index }}.duty" value="{{ $key }}">{{ $label }}
                                    </label>
                                @endforeach
                            </div>
                            @if($row['duty'] === 'duty')
                                <div class="space-y-2">
                                    <p class="text-[13px] text-[#777777]">Районы дежурства</p>
                                    <div class="flex flex-wrap gap-[5px]">
                                        @foreach(ScheduledControlTypes::DISTRICTS as $key => $label)
                                            <label class="tris-mobile-press relative inline-flex min-h-9 cursor-pointer items-center rounded-full bg-[#EAEAEA] px-3 py-2 text-[13px] text-[#666666] has-[:checked]:bg-[#2A1F1A] has-[:checked]:text-white focus-within:ring-2 focus-within:ring-[#999999]">
                                                <input type="checkbox" class="sr-only" wire:model="assignments.{{ $index }}.districts" value="{{ $key }}">{{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                            @if($row['duty'] !== 'off')
                                <details @if(filled($row['note'])) open @endif>
                                    <summary class="cursor-pointer text-[13px] text-[#777777]">Комментарий</summary>
                                    <input type="text" maxlength="300" wire:model="assignments.{{ $index }}.note" placeholder="Особенности смены…" aria-label="Комментарий: {{ $row['name'] }}" class="mt-2 w-full rounded-[16px] border-0 bg-[#F5F5F5] px-3 py-3 text-[15px]">
                                </details>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="space-y-3">
                <div class="flex items-baseline justify-between gap-2">
                    <h2 class="text-[16px] font-semibold">Поручения</h2>
                    <span class="text-[13px] text-[#777777]">{{ count($tasks) }}</span>
                </div>
                @foreach($tasks as $index => $task)
                    <div wire:key="shift-task-{{ $index }}" class="space-y-3 rounded-[24px] bg-white p-4">
                        <div class="flex items-center gap-2">
                            <input type="text" wire:model="tasks.{{ $index }}.title" maxlength="200" placeholder="Что нужно сделать?" aria-label="Название поручения" class="min-w-0 flex-1 border-0 bg-transparent p-0 text-[16px] font-medium outline-none placeholder:text-[#858585] focus:ring-0">
                            <button type="button" wire:click="removeTask({{ $index }})" aria-label="Удалить поручение" class="tris-mobile-press grid size-9 shrink-0 place-items-center rounded-full bg-[#F5F5F5] text-[#777777]"><x-heroicon-o-x-mark class="size-5"/></button>
                        </div>
                        <label class="flex min-h-10 items-center justify-between gap-3 border-t border-[#EAEAEA] pt-2 text-[13px] text-[#777777]">
                            <span class="flex items-center gap-2"><x-heroicon-o-clock class="size-5"/>Время</span>
                            <input type="time" wire:model="tasks.{{ $index }}.time" aria-label="Время поручения" class="rounded-[12px] border-0 bg-[#F5F5F5] p-2 text-[14px] text-[#2A1F1A]">
                        </label>
                        <p class="text-[13px] text-[#777777]">Кто выполняет</p>
                        <div class="flex flex-wrap gap-[5px]">
                            @foreach($assignments as $person)
                                @if($person['duty'] !== 'off')
                                    <label class="tris-mobile-press relative inline-flex min-h-9 cursor-pointer items-center rounded-full bg-[#EAEAEA] px-3 py-2 text-[13px] text-[#666666] has-[:checked]:bg-[#2A1F1A] has-[:checked]:text-white focus-within:ring-2 focus-within:ring-[#999999]">
                                        <input type="checkbox" wire:model="tasks.{{ $index }}.assignees" value="{{ $person['user_id'] }}" class="sr-only">{{ $person['name'] }}
                                    </label>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <button type="button" wire:click="addTask" @disabled(count($tasks) >= 40) class="tris-mobile-press flex min-h-14 w-full items-center gap-3 rounded-[24px] bg-white px-4 py-3 text-left text-[15px] font-medium disabled:opacity-50"><x-heroicon-o-plus class="size-5"/>Добавить поручение</button>
                <p class="px-1 text-[13px] leading-5 text-[#777777]">Поручения появятся в Фокусе у исполнителей после публикации.</p>
            </section>

            <x-mobile.page-action-bar class="tris-form-actions" :back="route('page-home')">
                <button type="submit" class="tris-action-primary" wire:loading.attr="disabled" wire:target="publish" wire:confirm="Опубликовать план на завтра? После публикации изменить его пока нельзя.">
                    <span wire:loading.remove wire:target="publish">Опубликовать план</span>
                    <span wire:loading wire:target="publish">Сохраняем…</span>
                </button>
            </x-mobile.page-action-bar>
        @endif
    </form>
</div>
