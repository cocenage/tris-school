<?php

use App\Models\User;
use App\Services\Calendar\EmployeeWorkCalendarManagementService;
use App\Services\Calendar\EmployeeWorkCalendarService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public string $month = '';

    public string $selectedDate = '';

    public bool $editingDay = false;
    public string $dayState = '';
    public string $dayReason = '';

    #[Locked]
    public ?int $employeeId = null;

    public function mount(?int $employee = null): void
    {
        $this->employeeId = $employee;

        $today = now(config('app.timezone', 'Europe/Rome'));
        $this->month = $today->format('Y-m');
        $this->selectedDate = $today->toDateString();

        $requestedMonth = request()->query('month');
        if (is_string($requestedMonth)) {
            $this->month = $requestedMonth;
            $month = $this->validMonth();
            $this->selectedDate = $month->isSameMonth($today) ? $today->toDateString() : $month->toDateString();
            $day = request()->query('day');

            if (is_string($day) && str_starts_with($day, $month->format('Y-m').'-')
                && validator(['day' => $day], ['day' => ['date_format:Y-m-d']])->passes()) {
                $this->selectedDate = $day;
            }
        }
    }

    public function previousMonth(): void
    {
        $this->shiftMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->shiftMonth(1);
    }

    protected function shiftMonth(int $direction): void
    {
        $current = $this->validMonth();
        $next = $current->copy()->addMonthsNoOverflow($direction);
        $this->month = $next->format('Y-m');
        $this->cancelDayEdit();

        if (! $this->calendar['days']->contains(fn (array $day) => $day['date'] === $this->selectedDate)) {
            $this->selectedDate = $next->toDateString();
        }
    }

    public function selectDate(string $date): void
    {
        $validated = validator(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']])->validate()['date'];
        $selected = Carbon::parse($validated, config('app.timezone', 'Europe/Rome'));
        $calendar = $this->calendar;

        abort_unless(collect($calendar['days'])->contains(fn (array $day) => $day['date'] === $selected->toDateString()), 403);

        $this->selectedDate = $selected->toDateString();
        $this->cancelDayEdit();
    }

    #[Computed]
    public function canChangeDay(): bool
    {
        $day = $this->selectedDay;
        return $this->employeeId !== null && $day
            && $day['date'] >= now('Europe/Rome')->toDateString()
            && in_array($day['actual_state'], ['planned_work', 'regular_day_off', 'no_work', 'approved_absence'], true)
            && ! $day['pending']
            && ! collect($day['sources'])->contains(fn ($source) => in_array($source['type'], ['day_off', 'vacation'], true) && ($source['status'] ?? null) === 'approved' && ! ($source['superseded'] ?? false))
            && app(EmployeeWorkCalendarManagementService::class)->canChangeOperationalDay(auth()->user(), $this->employee);
    }

    public function beginDayEdit(): void
    {
        abort_unless($this->canChangeDay, 403);
        $this->dayState = $this->selectedDay['actual_state'] === 'planned_work' ? 'regular_day_off' : 'planned_work';
        $this->dayReason = '';
        $this->editingDay = true;
    }

    public function cancelDayEdit(): void
    {
        $this->editingDay = false;
        $this->dayState = '';
        $this->dayReason = '';
        $this->resetValidation(['dayState', 'dayReason', 'reason']);
    }

    public function saveDayEdit(): void
    {
        abort_unless($this->canChangeDay && $this->editingDay, 403);
        $this->validate(['dayState' => ['required', 'in:planned_work,regular_day_off,approved_absence'], 'dayReason' => ['required', 'string', 'max:500']]);
        app(EmployeeWorkCalendarManagementService::class)->changeOperationalDay($this->employee, $this->selectedDate, $this->dayState, auth()->user(), $this->dayReason);
        unset($this->calendar, $this->canChangeDay);
        $this->cancelDayEdit();
    }

    public function markTodayNoWork(): void
    {
        abort_unless($this->employeeId !== null, 403);
        abort_unless($this->selectedDate === Carbon::now('Europe/Rome')->toDateString(), 403);

        $actor = auth()->user();
        abort_unless($actor, 403);

        app(EmployeeWorkCalendarManagementService::class)->markNoWorkToday($this->employee, $actor);
    }

    protected function validMonth(): Carbon
    {
        try {
            $month = Carbon::createFromFormat('!Y-m', $this->month, config('app.timezone', 'Europe/Rome'));
        } catch (Throwable) {
            $month = null;
        }

        if (! $month || $month->format('Y-m') !== $this->month || (int) $month->format('Y') < 2000 || (int) $month->format('Y') > 2100) {
            $month = now(config('app.timezone', 'Europe/Rome'))->startOfMonth();
            $this->month = $month->format('Y-m');
        }

        return $month->startOfMonth();
    }

    #[Computed]
    public function employee(): User
    {
        if ($this->employeeId !== null) {
            Gate::authorize('view-employee-calendars');

            return User::query()->activeStaff()
                ->whereIn('role', ['cleaner', 'supervisor'])
                ->findOrFail($this->employeeId);
        }

        $user = auth()->user();
        abort_unless($user?->isApproved() && in_array($user->role, ['cleaner', 'supervisor'], true), 403);

        return $user;
    }

    #[Computed]
    public function calendar(): array
    {
        Carbon::setLocale('ru');

        $month = $this->validMonth();
        $start = $month->copy()->startOfWeek(Carbon::MONDAY);
        $end = $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);
        $projection = app(EmployeeWorkCalendarService::class)->forEmployee($this->employee, $start, $end);
        $now = now('Europe/Rome');
        $today = $now->toDateString();
        $lastCompletedDay = $now->copy()->subDay()->toDateString();
        $days = collect();

        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $date = $cursor->toDateString();
            $record = $projection->get($date);
            $state = $record['state'] ?? 'unknown_schedule';
            $future = $date > $today;

            $days->push([
                'date' => $date,
                'day' => (int) $cursor->day,
                'in_month' => $cursor->month === $month->month,
                'today' => $date === $today,
                'state' => $state === 'planned_work' ? ($date <= $lastCompletedDay ? 'completed_workday' : ($date === $today ? 'today_workday' : 'planned_work')) : ($future && $state === 'regular_day_off' ? 'future_day_off' : $state),
                'actual_state' => $state,
                'future' => $future,
                'pending' => (bool) ($record['pending'] ?? false),
                'request_declined' => (bool) ($record['request_declined'] ?? false),
                'sources' => $record['sources'] ?? [],
            ]);
        }

        return [
            'month' => $month,
            'label' => $month->translatedFormat('F Y'),
            'days' => $days,
            'weeks' => $days->chunk(7),
        ];
    }

    public function getSelectedDayProperty(): ?array
    {
        return collect($this->calendar['days'])->firstWhere('date', $this->selectedDate);
    }

    protected function stateLabel(string $state): string
    {
        return match ($state) {
            'no_work' => 'Работа не назначена',
            'future_unassigned' => 'Пока не назначено',
            'completed_workday' => 'Рабочий день завершён по графику',
            'planned_work', 'today_workday' => 'Рабочий день по графику',
            'regular_day_off', 'future_day_off' => 'Регулярный выходной',
            'approved_absence' => 'Отгул / отпуск',
            'not_employed' => 'До даты начала работы',
            default => 'График не зафиксирован',
        };
    }

    protected function stateClass(string $state): string
    {
        return match ($state) {
            'no_work', 'future_unassigned' => 'bg-white text-[#59616B]',
            'completed_workday' => 'bg-[#E3F0E5] text-[#417850]',
            'planned_work' => 'bg-white text-[#222222]',
            'today_workday' => 'bg-[#EDF6EF] text-[#417850]',
            'regular_day_off' => 'bg-[#FCE8E8] text-[#A72B2B]',
            'future_day_off' => 'bg-[#FFF2F2] text-[#A72B2B]',
            'approved_absence' => 'bg-[#FFF2CC] text-[#805B00]',
            'not_employed' => 'bg-white text-black/35',
            default => 'bg-white text-[#666B73]',
        };
    }
};
?>

<x-slot:header>
    <div class="flex h-[70px] items-center gap-3 px-4 text-[#213259]">
        <a href="{{ $employeeId === null ? route('page-profile') : route('page-users.show', ['employee' => $employeeId]) }}" aria-label="Назад" class="p-2">
            <x-heroicon-o-arrow-left class="size-5" />
        </a>
    </div>
</x-slot:header>

<main wire:poll.60s.visible class="min-h-[calc(100dvh-70px)] bg-white px-4 pb-8 pt-3">
    @if($employeeId !== null && auth()->user()->canViewAllStaffActivity() && ! app(\App\Services\RolePreviewContext::class)->isActive())
        <a href="{{ route('page-users.show', ['employee' => $employeeId]) }}" wire:navigate class="mb-5 flex items-center gap-3 text-[#222]" aria-label="Открыть профиль {{ $this->employee->name }}">
            <span class="grid size-10 shrink-0 place-items-center overflow-hidden rounded-full bg-[#F5F5F5] text-[#777]">
                @if($this->employee->avatar_url)<img src="{{ $this->employee->avatar_url }}" alt="" class="size-full object-cover" />@else{{ mb_substr($this->employee->name, 0, 1) }}@endif
            </span>
            <x-mobile.page-header :title="$this->employee->name" class="min-w-0 flex-1" />
            <x-heroicon-o-chevron-right class="size-4 shrink-0 text-[#999]" />
        </a>
    @else
        <x-mobile.page-header :title="$employeeId === null ? 'Мой календарь' : $this->employee->name" class="mb-5" />
    @endif
    <section aria-label="Календарь сотрудника" class="py-2">
        <div class="mb-4 flex items-center justify-between gap-3">
            <button type="button" wire:click="previousMonth" aria-label="Предыдущий месяц" class="flex size-10 items-center justify-center rounded-full bg-white text-[#213259]">
                <x-heroicon-o-chevron-left class="size-5" />
            </button>
            <h2 class="text-center text-[18px] font-semibold capitalize text-[#111]">{{ $this->calendar['label'] }}</h2>
            <button type="button" wire:click="nextMonth" aria-label="Следующий месяц" class="flex size-10 items-center justify-center rounded-full bg-white text-[#213259]">
                <x-heroicon-o-chevron-right class="size-5" />
            </button>
        </div>

        <div class="mb-2 grid grid-cols-7 gap-1 text-center text-[11px] font-medium text-black/45" aria-hidden="true">
            @foreach (['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $weekday)
                <span class="py-1">{{ $weekday }}</span>
            @endforeach
        </div>

        <div class="space-y-1">
            @foreach ($this->calendar['weeks'] as $week)
                <div class="grid grid-cols-7 gap-1">
                    @foreach ($week as $day)
                        @php
                            $stateClass = $this->stateClass($day['state']);
                            $selected = $this->selectedDate === $day['date'];
                        @endphp
                        <button
                            type="button"
                            wire:key="calendar-day-{{ $day['date'] }}"
                            wire:click="selectDate('{{ $day['date'] }}')"
                            aria-label="{{ $day['date'] }} — {{ $this->stateLabel($day['state']) }}{{ $day['pending'] ? ', заявка ожидает решения' : '' }}{{ $day['request_declined'] ? ', заявка отклонена или отменена' : '' }}"
                            aria-pressed="{{ $selected ? 'true' : 'false' }}"
                            @if ($day['today']) aria-current="date" @endif
                            @class([
                                'relative flex aspect-square min-w-0 items-center justify-center rounded-[14px] text-[14px]',
                                $stateClass,
                                'opacity-35' => ! $day['in_month'] && ! ($day['future'] && $day['actual_state'] === 'regular_day_off'),
                                'opacity-75' => ! $day['in_month'] && $day['future'] && $day['actual_state'] === 'regular_day_off',
                                'font-bold after:absolute after:bottom-1 after:left-1/2 after:h-0.5 after:w-3 after:-translate-x-1/2 after:rounded-full after:bg-current' => $selected,
                                
                                'font-bold' => $day['today'] || $selected,
                                'font-medium' => ! $day['today'] && ! $selected,
                            ])
                        >
                            {{ $day['day'] }}
                            @if ($day['request_declined'])
                                <span class="absolute right-1 top-1 size-1.5 rounded-full bg-[#B66A6A]" aria-hidden="true"></span>
                            @endif
                            @if ($day['pending'])
                                <span class="absolute bottom-[4px] h-[4px] w-[4px] rounded-full bg-[#2D6494]" aria-hidden="true"></span>
                            @endif
                        </button>
                    @endforeach
                </div>
            @endforeach
        </div>
    </section>

    <section aria-label="Обозначения" class="mt-4 grid grid-cols-2 gap-x-3 gap-y-2 text-[12px] text-black/65">
        <div class="flex items-center gap-2"><span class="size-3 rounded-full bg-[#E3F0E5]"></span>Прошедший рабочий</div>
        <div class="flex items-center gap-2"><span class="size-3 rounded-full border border-[#D5E6D8] bg-[#EDF6EF]"></span>Сегодня, рабочий</div>
        <div class="flex items-center gap-2"><span class="size-3 rounded-full bg-[#FCE8E8]"></span>Выходной</div>
        <div class="flex items-center gap-2"><span class="size-3 rounded-full bg-[#FFF2CC]"></span>Отгул / отпуск</div>
        <div class="flex items-center gap-2"><span class="size-3 rounded-full border border-black/10 bg-white"></span>Будущий / нет данных</div>
        <div class="flex items-center gap-2"><span class="size-2 rounded-full bg-[#2D6494]"></span>Заявка на рассмотрении</div>
        <div class="flex items-center gap-2"><span class="size-2 rounded-full bg-[#B66A6A]"></span>Заявка отклонена / отменена</div>
    </section>

    @if ($this->selectedDay)
        <section aria-live="polite" class="mt-5 border-t border-black/10 bg-white py-4">
            <h2 class="text-[16px] font-semibold text-[#111]">{{ \Carbon\Carbon::parse($this->selectedDay['date'])->translatedFormat('j F Y') }}</h2>
            <p class="mt-1 text-[14px] {{ str_contains($this->stateClass($this->selectedDay['state']), 'text-[#A72B2B]') ? 'text-[#A72B2B]' : 'text-black/65' }}">
                {{ $this->selectedDay['actual_state'] === 'regular_day_off' && collect($this->selectedDay['sources'])->contains(fn ($source) => $source['type'] === 'manual_adjustment' && ($source['state'] ?? null) === 'regular_day_off' && ! ($source['superseded'] ?? false) && ! ($source['is_reversal'] ?? false)) ? 'Внеплановый выходной' : $this->stateLabel($this->selectedDay['state']) }}
            </p>
            @if ($this->selectedDay['pending'])
                <p class="mt-2 text-[13px] text-[#2D6494]">Есть заявка, ожидающая решения. Текущий статус дня сохранён.</p>
            @endif

            @if ($this->canChangeDay)
                @if ($editingDay)
                    <div class="mt-4 space-y-3">
                        <div class="grid grid-cols-3 gap-2">
                            @foreach(['planned_work' => 'Рабочий день', 'regular_day_off' => 'Выходной', 'approved_absence' => 'Отгул'] as $value => $label)
                                <button type="button" wire:click="$set('dayState', '{{ $value }}')" aria-pressed="{{ $dayState === $value ? 'true' : 'false' }}" @class(['min-h-12 rounded-2xl px-3 text-sm font-medium', 'bg-[#F0F7F1] text-[#417850]' => $value === 'planned_work', 'bg-[#FCE8E8] text-[#A72B2B]' => $value === 'regular_day_off', 'bg-[#FFF2CC] text-[#805B00]' => $value === 'approved_absence', 'font-semibold underline underline-offset-4 decoration-2' => $dayState === $value])>{{ $label }}</button>
                            @endforeach
                        </div>
                        <textarea wire:model="dayReason" rows="2" required maxlength="500" aria-label="Причина изменения (обязательно)" placeholder="{{ $dayState === 'regular_day_off' ? 'Причина внепланового выходного' : 'Причина изменения' }}" class="w-full rounded-2xl bg-[#F5F5F5] p-3 text-sm"></textarea>
                        @error('dayState')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        @error('dayReason')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        @error('reason')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        <div class="flex items-center gap-3">
                            <button type="button" wire:click="cancelDayEdit" class="min-h-12 flex-1 text-sm text-black/60">Отмена</button>
                            <button type="button" wire:click="saveDayEdit" wire:loading.attr="disabled" class="tris-action-primary min-h-12 flex-1 rounded-full px-4 text-sm font-semibold">Сохранить</button>
                        </div>
                    </div>
                @else
                    <button type="button" wire:click="beginDayEdit" class="mt-3 flex min-h-12 w-full items-center gap-3 border-b border-black/5 text-left text-sm font-medium">
                        <x-heroicon-o-pencil-square class="size-5 shrink-0 text-black/60" /> Изменить день
                        <x-heroicon-o-chevron-right class="ml-auto size-4 text-black/40" />
                    </button>
                @endif
            @endif

            @if ($employeeId !== null
                && $this->selectedDay['date'] === \Carbon\Carbon::now('Europe/Rome')->toDateString()
                && $this->selectedDay['actual_state'] === 'planned_work'
                && auth()->user()?->is_active
                && in_array(auth()->user()?->role, ['admin', 'supervisor'], true))
                <button type="button" wire:click="markTodayNoWork" wire:loading.attr="disabled"
                    class="mt-4 inline-flex min-h-11 items-center justify-center rounded-full bg-[#E6E8EB] px-4 text-sm font-semibold text-[#39414B] hover:bg-[#D8DCE1] disabled:opacity-50">
                    Отметить «Работа не назначена»
                </button>
                @error('no_work')<p class="mt-2 text-sm text-[#A72B2B]">{{ $message }}</p>@enderror
            @endif

            @if (! empty($this->selectedDay['sources']))
                <ul class="mt-4 space-y-3 text-[13px] text-black/65">
                    @foreach ($this->selectedDay['sources'] as $source)
                        <li wire:key="calendar-source-{{ $source['type'] }}-{{ $source['id'] ?? $source['request_day_id'] ?? 'entry' }}">
                            @if ($source['type'] === 'manual_adjustment')
                                <div class="font-medium text-[#222]">{{ ($source['state'] ?? null) === 'regular_day_off' ? 'Внеплановый выходной' : 'Изменение графика' }}@if($source['superseded'] ?? false) · Изменено @endif</div>
                                <p class="mt-1 whitespace-pre-wrap break-words">Причина: {{ $source['reason'] ?: 'Не указана' }}</p>
                                @if ($source['actor_name'])<span class="mt-1 block text-black/45">{{ $source['actor_name'] }}</span>@endif
                            @else
                                <div class="font-medium text-[#222]">{{ $source['type'] === 'vacation' ? 'Отпуск' : 'Заявка на выходной' }}@if(($source['superseded'] ?? false) || $source['status'] !== 'approved') · <span class="{{ $source['status'] === 'pending' && ! ($source['superseded'] ?? false) ? 'text-[#2D6494]' : 'text-[#A72B2B]' }}">{{ ($source['superseded'] ?? false) ? 'Изменено' : (['pending' => 'Ожидает решения', 'rejected' => 'Отклонено', 'cancelled' => 'Отменено', 'canceled' => 'Отменено'][$source['status']] ?? 'Статус неизвестен') }}</span>@endif</div>
                                <p class="mt-1 whitespace-pre-wrap break-words">{{ $source['reason'] ?: 'Причина не указана' }}</p>
                                @if (filled($source['admin_comment']))<p class="mt-1 whitespace-pre-wrap break-words">Комментарий: {{ $source['admin_comment'] }}</p>@endif
                                @if ($source['reviewer_name'] || $source['reviewed_at'])<span class="mt-1 block text-black/45">{{ $source['reviewer_name'] }} @if($source['reviewed_at']) · {{ \Carbon\Carbon::parse($source['reviewed_at'])->timezone('Europe/Rome')->format('d.m.Y') }}@endif</span>@endif
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</main>
