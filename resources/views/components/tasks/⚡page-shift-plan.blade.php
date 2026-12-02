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
use Livewire\Component;

new class extends Component {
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
        $this->loadDay();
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

    public function updatedDate(): void
    {
        $this->validateOnly('date', ['date' => ['required', 'date_format:Y-m-d']]);
        $this->loadDay();
    }

    public function stepDay(int $direction): void
    {
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $this->validateOnly('date', ['date' => ['required', 'date_format:Y-m-d']]);
        $this->date = CarbonImmutable::parse($this->date, 'Europe/Rome')->addDays($direction)->toDateString();
        $this->loadDay();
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
                'duty' => $districts !== [] ? 'duty' : (in_array($state, ['regular_day_off', 'approved_absence'], true) ? 'off' : ''),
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

<x-slot:header><span class="sr-only">Планирование смены</span></x-slot:header>
<section class="min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-[120px] text-[#222]">
    <div class="mx-auto max-w-[640px] space-y-5">
        <h1 class="text-[36px] leading-[1.13]">Планирование смены</h1>
        <div class="flex items-center justify-between gap-3">
            <button type="button" wire:click="stepDay(-1)" aria-label="Предыдущий день" class="grid size-10 place-items-center rounded-full bg-white"><x-heroicon-o-chevron-left class="size-5"/></button>
            <input type="date" wire:model.live="date" aria-label="Дата смены" class="min-w-0 flex-1 border-0 bg-transparent text-center text-[17px] font-medium">
            <button type="button" wire:click="stepDay(1)" aria-label="Следующий день" class="grid size-10 place-items-center rounded-full bg-white"><x-heroicon-o-chevron-right class="size-5"/></button>
        </div>

        @if($errors->any())
            <div role="alert" class="rounded-[20px] bg-white px-4 py-3 text-[13px] text-[#A83C3C]">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif

        @if(!$this->ready)
            <p class="rounded-[24px] bg-white p-4 text-[14px] text-[#777]">Требуется установка миграции планирования смены.</p>
        @elseif($this->published)
            <section class="space-y-3 rounded-[24px] bg-white p-4">
                <div class="flex items-center gap-2 text-[#417850]"><x-mobile.dock-icon name="approved"/><span class="text-[15px] font-medium">План опубликован в Академии</span></div>
                <p class="text-[13px] text-[#777]">Поручения доступны назначенным сотрудникам в Фокусе и системе задач. Отправка в Telegram пока не подключена.</p>
                <div class="whitespace-pre-wrap break-words text-[14px] leading-relaxed">{{ $this->published->telegram_text }}</div>
                <button type="button" x-data="{copied:false}" x-on:click="try { await navigator.clipboard.writeText(@js($this->published->telegram_text)); copied=true } catch { copied=false }" class="rounded-full bg-[#F0F0F0] px-4 py-3 text-[14px]" x-text="copied?'Скопировано':'Скопировать для Telegram'"></button>
            </section>
        @else
            <section class="space-y-2">
                <h2 class="px-1 text-[14px] font-medium text-[#777]">Распределение обязанностей</h2>
                <div class="divide-y divide-[#EEE] rounded-[24px] bg-white px-4">
                    @foreach($assignments as $index => $row)
                        <div wire:key="shift-person-{{ $row['user_id'] }}" class="space-y-3 py-4">
                            <div class="flex items-center gap-3">
                                <div class="grid size-9 shrink-0 place-items-center rounded-full bg-[#EAEAEA] text-[13px] text-[#777]">{{ mb_substr($row['name'], 0, 1) }}</div>
                                <span class="min-w-0 flex-1 break-words text-[15px] font-medium">{{ $row['name'] }}</span>
                                <select wire:model.live="assignments.{{ $index }}.duty" aria-label="Обязанности: {{ $row['name'] }}" class="max-w-[52%] rounded-[12px] border-0 bg-[#F5F5F5] py-2 pl-3 pr-7 text-[13px]">
                                    <option value="">Не выбрано</option>
                                    @foreach(ShiftPlanService::DUTIES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                </select>
                            </div>
                            @if($row['duty'] === 'duty')
                                <div class="flex flex-wrap gap-2">
                                    @foreach(ScheduledControlTypes::DISTRICTS as $key => $label)
                                        <label class="cursor-pointer rounded-full bg-[#F5F5F5] px-3 py-2 text-[12px] has-[:checked]:bg-[#2A1F1A] has-[:checked]:text-white">
                                            <input type="checkbox" class="sr-only" wire:model="assignments.{{ $index }}.districts" value="{{ $key }}">{{ $label }}
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                            @if($row['duty'] !== 'off')
                                <input type="text" maxlength="300" wire:model="assignments.{{ $index }}.note" placeholder="Комментарий к обязанностям" aria-label="Комментарий: {{ $row['name'] }}" class="w-full rounded-[12px] border-0 bg-[#F5F5F5] px-3 py-2.5 text-[13px]">
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
            <section class="space-y-2">
                <h2 class="px-1 text-[14px] font-medium text-[#777]">Поручения</h2>
                @foreach($tasks as $index => $task)
                    <div wire:key="shift-task-{{ $index }}" class="space-y-3 rounded-[24px] bg-white p-4">
                        <div class="flex items-center gap-2">
                            <input type="text" wire:model="tasks.{{ $index }}.title" maxlength="200" placeholder="Название поручения" aria-label="Название поручения" class="min-w-0 flex-1 rounded-[12px] border-0 bg-[#F5F5F5] px-3 py-3 text-[14px]">
                            <button type="button" wire:click="removeTask({{ $index }})" aria-label="Удалить поручение" class="grid size-9 shrink-0 place-items-center text-[#777]"><x-heroicon-o-x-mark class="size-5"/></button>
                        </div>
                        <label class="flex items-center justify-between gap-3 text-[13px] text-[#777]">Время (необязательно)<input type="time" wire:model="tasks.{{ $index }}.time" class="rounded-[12px] border-0 bg-[#F5F5F5] p-2 text-[#222]"></label>
                        <p class="text-[12px] text-[#777]">Исполнители</p>
                        <div class="flex flex-wrap gap-2">
                            @foreach($assignments as $person)
                                @if($person['duty'] !== 'off')
                                    <label class="cursor-pointer rounded-full bg-[#F5F5F5] px-3 py-2 text-[12px] has-[:checked]:bg-[#2A1F1A] has-[:checked]:text-white"><input type="checkbox" wire:model="tasks.{{ $index }}.assignees" value="{{ $person['user_id'] }}" class="sr-only">{{ $person['name'] }}</label>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <button type="button" wire:click="addTask" class="flex w-full items-center gap-3 rounded-[24px] bg-white px-4 py-4 text-left text-[14px]"><x-heroicon-o-plus class="size-5"/>Добавить поручение</button>
            </section>
            <button type="button" wire:click="publish" wire:loading.attr="disabled" wire:target="publish" wire:confirm="Опубликовать план? Поручения появятся у исполнителей. В первой версии план нельзя изменить после публикации." class="tris-mobile-press w-full rounded-[30px_20px_30px_30px] border border-[#EAF5FF] bg-gradient-to-br from-[#3489EC] via-[#B8D9FF] to-[#E1EFFF] px-5 py-4 text-[15px] font-semibold text-[#163B65] disabled:opacity-50">
                <span wire:loading.remove wire:target="publish">Опубликовать план</span><span wire:loading wire:target="publish">Сохранение…</span>
            </button>
            <p class="text-center text-[12px] text-[#858585]">Публикация в Академии. Текст для Telegram будет готов после сохранения.</p>
        @endif
    </div>
</section>
