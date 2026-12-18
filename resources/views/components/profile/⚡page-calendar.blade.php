<?php

use App\Models\EmployeeCalendarAttendance;
use App\Models\User;
use App\Services\Calendar\EmployeeCalendarAttendanceService;
use App\Services\Calendar\EmployeeWorkCalendarManagementService;
use App\Services\Calendar\EmployeeWorkCalendarService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public string $month = '';

    public string $selectedDate = '';

    public bool $editingDay = false;

    public string $dayState = '';

    public string $dayReason = '';

    public string $employeeId = '';

    #[Locked]
    public bool $employeeSpecificRoute = false;

    public string $replacementDate = '';

    public string $adjustmentReason = '';

    public ?string $calendarMessage = null;

    public function mount(?int $employee = null): void
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->status === 'approved', 403);
        abort_unless(
            in_array($actor->role, ['cleaner', 'supervisor'], true) || $actor->canViewAllEmployeeCalendars(),
            403,
        );

        $today = CarbonImmutable::now('Europe/Rome');
        $requestedMonth = request()->query('month');
        $this->month = is_string($requestedMonth) ? $requestedMonth : $today->format('Y-m');
        $month = $this->validMonth();
        $this->selectedDate = $month->isSameMonth($today) ? $today->toDateString() : $month->toDateString();
        $requestedDay = request()->query('day');
        if (is_string($requestedDay)
            && str_starts_with($requestedDay, $month->format('Y-m').'-')
            && validator(['day' => $requestedDay], ['day' => ['date_format:Y-m-d']])->passes()) {
            $this->selectedDate = $requestedDay;
        }

        $this->employeeSpecificRoute = $employee !== null;

        if ($this->employeeSpecificRoute) {
            abort_unless($actor->can('view-employee-calendars'), 403);
        }

        if ($actor->role === 'cleaner') {
            $this->employeeId = (string) $actor->id;

            return;
        }

        $requestedEmployee = $employee ?? request()->query('employee');
        $this->employeeId = is_numeric($requestedEmployee)
            ? (string) $requestedEmployee
            : (string) ($actor->role === 'supervisor' ? $actor->id : ($this->availableEmployees->first()?->id ?? ''));
        $this->employee;
        abort_if($this->employeeId === '', 404);
    }

    public function updatingEmployeeId(): void
    {
        if ($this->employeeSpecificRoute) {
            throw new \Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException('employeeId');
        }
    }

    public function updatedEmployeeId(): void
    {
        $this->employee;
        $this->replacementDate = '';
        $this->adjustmentReason = '';
        $this->calendarMessage = null;
    }

    public function previousMonth(): void
    {
        $this->shiftMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->shiftMonth(1);
    }

    public function currentMonth(): void
    {
        $today = CarbonImmutable::now('Europe/Rome');
        $this->month = $today->startOfMonth()->format('Y-m');
        $this->selectedDate = $today->toDateString();
        $this->replacementDate = '';
        $this->adjustmentReason = '';
    }

    protected function shiftMonth(int $direction): void
    {
        $next = $this->validMonth()->addMonthsNoOverflow($direction);
        $this->month = $next->format('Y-m');
        $this->cancelDayEdit();

        if (! str_starts_with($this->selectedDate, $next->format('Y-m'))) {
            $this->selectedDate = $next->toDateString();
            $this->replacementDate = '';
            $this->adjustmentReason = '';
        }
    }

    public function selectDate(string $date): void
    {
        $validated = validator(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']])->validate()['date'];
        $selected = CarbonImmutable::parse($validated, 'Europe/Rome');

        abort_unless(collect($this->calendar['days'])->contains(fn (array $day) => $day['date'] === $selected->toDateString()), 403);

        $this->selectedDate = $selected->toDateString();
        $this->cancelDayEdit();
        $this->replacementDate = '';
        $this->adjustmentReason = '';
        $this->calendarMessage = null;
    }

    public function getCanChangeDayProperty(): bool
    {
        $day = $this->selectedDay;
        $actor = auth()->user();

        return $day !== null
            && $day['date'] >= CarbonImmutable::now('Europe/Rome')->toDateString()
            && in_array($day['state'], ['planned_work', 'regular_day_off', 'no_work', 'approved_absence'], true)
            && ! $day['pending']
            && ! collect($day['sources'])->contains(fn (array $source): bool =>
                in_array($source['type'] ?? null, ['day_off', 'vacation'], true)
                && in_array($source['status'] ?? null, ['pending', 'approved'], true)
                && ! ($source['superseded'] ?? false))
            && $actor
            && app(EmployeeWorkCalendarManagementService::class)->canChangeOperationalDay($actor, $this->employee);
    }

    public function beginDayEdit(): void
    {
        abort_unless($this->canChangeDay, 403);
        $this->dayState = $this->selectedDay['state'] === 'planned_work' ? 'regular_day_off' : 'planned_work';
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
        $this->validate([
            'dayState' => ['required', 'in:planned_work,regular_day_off,approved_absence'],
            'dayReason' => ['required', 'string', 'max:500'],
        ]);
        app(EmployeeWorkCalendarManagementService::class)->changeOperationalDay(
            $this->employee,
            $this->selectedDate,
            $this->dayState,
            auth()->user(),
            $this->dayReason,
        );
        unset($this->calendar, $this->canChangeDay);
        $this->cancelDayEdit();
    }

    public function markTodayNoWork(): void
    {
        abort_unless($this->selectedDate === CarbonImmutable::now('Europe/Rome')->toDateString(), 403);
        app(EmployeeWorkCalendarManagementService::class)->markNoWorkToday($this->employee, auth()->user());
        unset($this->calendar);
    }

    public function markArrival(EmployeeCalendarAttendanceService $attendance): void
    {
        $employee = $this->employee;
        $actor = auth()->user();
        abort_unless($employee->is($actor), 403);

        $attendance->markToday($employee, $actor);
        $this->currentMonth();
        $this->calendarMessage = 'Приход отмечен. Повторная отметка не создаёт новую запись.';
    }

    public function moveRegularDayOff(EmployeeWorkCalendarManagementService $management): void
    {
        abort_unless(auth()->user()?->isAdmin() || auth()->user()?->canEditEmployeeCalendars(), 403);

        $management->adjust(
            $this->employee,
            [
                'operation' => 'move_regular_day_off',
                'date' => $this->selectedDate,
                'replacement_date' => $this->replacementDate,
            ],
            auth()->user(),
            $this->adjustmentReason,
        );

        $this->replacementDate = '';
        $this->adjustmentReason = '';
        $this->calendarMessage = 'Выходной перенесён. Изменение записано в историю.';
    }

    protected function validMonth(): Carbon
    {
        try {
            $month = Carbon::createFromFormat('!Y-m', $this->month, 'Europe/Rome');
        } catch (Throwable) {
            $month = null;
        }

        if (! $month || $month->format('Y-m') !== $this->month
            || (int) $month->format('Y') < 2000 || (int) $month->format('Y') > 2100) {
            $month = Carbon::now('Europe/Rome')->startOfMonth();
            $this->month = $month->format('Y-m');
        }

        return $month->startOfMonth();
    }

    public function getEmployeeProperty(): User
    {
        $actor = auth()->user();
        abort_unless($actor, 403);
        $id = (int) $this->employeeId;

        if (! $this->employeeSpecificRoute && $id === (int) $actor->id) {
            abort_unless(
                in_array($actor->role, ['cleaner', 'supervisor'], true) && $actor->status === 'approved',
                403,
            );

            return $actor;
        }

        abort_unless($actor->can('view-employee-calendars'), 403);

        if (! $this->employeeSpecificRoute && ! $actor->isAdmin()) {
            abort_unless($actor->calendarPermission?->can_view_all_calendars, 403);
        }

        return User::query()
            ->whereKey($id)
            ->whereIn('role', ['cleaner', 'supervisor'])
            ->where('status', 'approved')
            ->where('is_active', true)
            ->firstOrFail();
    }

    public function getAvailableEmployeesProperty()
    {
        if (! auth()->user()?->canViewAllEmployeeCalendars()) {
            return collect();
        }

        return User::query()
            ->whereIn('role', ['cleaner', 'supervisor'])
            ->where('status', 'approved')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public function getCalendarProperty(): array
    {
        $month = $this->validMonth();
        $start = $month->copy()->startOfWeek(Carbon::MONDAY);
        $end = $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);
        $projection = app(EmployeeWorkCalendarService::class)->forEmployee($this->employee, $start, $end);
        $attendance = app(EmployeeCalendarAttendanceService::class)->forEmployee($this->employee, $start, $end);
        $today = CarbonImmutable::now('Europe/Rome')->toDateString();
        $days = collect();

        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addDay()) {
            $date = $cursor->toDateString();
            $record = $projection->get($date, []);
            $arrival = $attendance->get($date);
            $state = $record['state'] ?? 'unknown_schedule';
            $displayState = $this->displayState($state, $record, $arrival instanceof EmployeeCalendarAttendance);

            $days->push([
                'date' => $date,
                'day' => (int) $cursor->day,
                'in_month' => $cursor->month === $month->month,
                'today' => $date === $today,
                'past' => $date < $today,
                'state' => $state,
                'display_state' => $displayState,
                'pending' => (bool) ($record['pending'] ?? false),
                'arrival' => $arrival ? [
                    'marked_at' => $arrival->marked_at?->timezone('Europe/Rome')->format('H:i'),
                    'marked_at_iso' => $arrival->marked_at?->timezone('Europe/Rome')->toIso8601String(),
                    'marked_by' => $arrival->marked_by_name_snapshot,
                ] : null,
                'sources' => $record['sources'] ?? [],
            ]);
        }

        return [
            'month' => $month,
            'label' => $month->locale('ru')->translatedFormat('F Y'),
            'days' => $days,
            'weeks' => $days->chunk(7),
        ];
    }

    public function getSelectedDayProperty(): ?array
    {
        return collect($this->calendar['days'])->firstWhere('date', $this->selectedDate);
    }

    public function getMonthlyReportProperty(): array
    {
        $days = $this->calendar['days']->where('in_month', true);

        return [
            'regular_schedule_off_days' => $days->where('display_state', 'regular_day_off')->count(),
            'additional_day_off_days' => $days->filter(fn (array $day): bool => in_array($day['display_state'], [
                'additional_day_off',
                'approved_day_off',
            ], true))->count(),
            'paid_vacation_days' => $days->where('display_state', 'approved_paid_leave')->count(),
            'unpaid_leave_days' => $days->where('display_state', 'approved_unpaid_leave')->count(),
            'planned_workdays' => $days->filter(fn (array $day): bool => in_array($day['display_state'], [
                'attendance_confirmed',
                'attendance_unconfirmed',
            ], true))->count(),
            'confirmed_attendance_days' => $days->where('display_state', 'attendance_confirmed')->count(),
            'unmarked_workdays' => $days->where('display_state', 'attendance_unconfirmed')->count(),
        ];
    }

    public function getCanViewAllProperty(): bool
    {
        return (bool) auth()->user()?->canViewAllEmployeeCalendars();
    }

    public function getCanEditProperty(): bool
    {
        $actor = auth()->user();

        return (bool) ($actor?->isAdmin() || $actor?->canEditEmployeeCalendars());
    }

    public function getCanMarkArrivalProperty(): bool
    {
        $day = $this->selectedDay;

        return $this->employee->is(auth()->user())
            && $this->selectedDate === CarbonImmutable::now('Europe/Rome')->toDateString()
            && ($day['state'] ?? null) === 'planned_work'
            && ! ($day['pending'] ?? false)
            && $day['arrival'] === null;
    }

    protected function displayState(string $state, array $record, bool $hasArrival): string
    {
        if ($hasArrival) {
            return 'attendance_confirmed';
        }

        if ($state === 'planned_work') {
            return 'attendance_unconfirmed';
        }

        $sources = collect($record['sources'] ?? [])
            ->filter(fn (array $source): bool => ! ($source['superseded'] ?? false) && ! ($source['is_reversal'] ?? false));

        if ($state === 'regular_day_off') {
            $adjustment = $sources
                ->filter(fn (array $source): bool => ($source['type'] ?? null) === 'manual_adjustment')
                ->last();
            $newState = $adjustment['new_state'] ?? [];
            $isMovedDayOff = ($newState['replacement_state'] ?? null) === 'regular_day_off'
                && ($adjustment['replacement_date'] ?? null) === ($record['date'] ?? null);
            $isManualDayOff = ($newState['state'] ?? null) === 'regular_day_off'
                && ($adjustment['starts_on'] ?? null) === ($record['date'] ?? null);

            return $isMovedDayOff || $isManualDayOff ? 'additional_day_off' : 'regular_day_off';
        }

        if ($state === 'approved_absence') {
            if ($sources->contains(fn (array $source): bool => ($source['category'] ?? null) === 'unpaid_leave')) {
                return 'approved_unpaid_leave';
            }

            if ($sources->contains(fn (array $source): bool => ($source['category'] ?? null) === 'vacation')
                || $sources->contains(fn (array $source): bool => ($source['type'] ?? null) === 'vacation' && ($source['status'] ?? null) === 'approved')) {
                return 'approved_paid_leave';
            }

            return 'approved_day_off';
        }

        return $state;
    }

    protected function stateLabel(string $state): string
    {
        return match ($state) {
            'attendance_confirmed' => 'Подтверждённая явка',
            'attendance_unconfirmed' => 'Плановый рабочий день',
            'regular_day_off' => 'Выходной по графику',
            'additional_day_off' => 'Дополнительный выходной',
            'approved_day_off' => 'Подтверждённый выходной',
            'approved_paid_leave' => 'Оплачиваемый отпуск',
            'approved_unpaid_leave' => 'Неоплачиваемый отгул',
            'not_employed' => 'До даты начала работы',
            default => 'График не зафиксирован',
        };
    }

    protected function stateClass(string $state): string
    {
        return match ($state) {
            'attendance_confirmed' => 'bg-[#E7F6EC] text-[#27683C]',
            'attendance_unconfirmed' => 'border border-[#DCE0E5] bg-white text-[#26344D]',
            'regular_day_off', 'additional_day_off', 'approved_day_off', 'approved_paid_leave' => 'bg-[#FCE8E8] text-[#A72B2B]',
            'approved_unpaid_leave' => 'bg-[#FFF2CC] text-[#805B00]',
            'not_employed', 'unknown_schedule' => 'bg-[#F1F2F4] text-[#666B73]',
            default => 'bg-white text-black/35',
        };
    }
};
?>

<x-slot:header>
    <div class="flex h-[70px] items-center gap-3 px-4 text-[#213259]">
        <a href="{{ ! $employeeSpecificRoute ? route('page-profile') : route('page-users.show', ['employee' => $employeeId]) }}" aria-label="Назад" class="p-2">
            <x-heroicon-o-arrow-left class="size-5" />
        </a>
        <span class="text-[18px] leading-none">{{ $this->canViewAll ? 'Календарь сотрудника' : 'Мой календарь' }}</span>
    </div>
</x-slot:header>

<main class="min-h-[calc(100dvh-70px)] bg-white px-4 pb-8 pt-3">
    @if ($this->employeeSpecificRoute || $this->employeeId !== (string) auth()->id() && ! $this->canViewAll)
        <p class="mb-4 font-medium">{{ $this->employee->name }}</p>
    @elseif ($this->canViewAll)
        <label for="calendar-employee" class="mb-3 block text-[12px] font-medium text-black/55">Сотрудник</label>
        <select id="calendar-employee" wire:model.live="employeeId" class="mb-4 min-h-11 w-full rounded-xl border border-black/10 bg-white px-3 text-[14px] text-[#213259] sm:max-w-sm">
            @foreach ($this->availableEmployees as $availableEmployee)
                <option value="{{ $availableEmployee->id }}">{{ $availableEmployee->name }}</option>
            @endforeach
        </select>
    @endif

    <p class="mb-4 text-[13px] leading-[1.45] text-black/60">
        Рабочий день по графику без отметки о явке не считается прогулом.
    </p>

    <section aria-label="Календарь сотрудника" class="mx-auto max-w-lg rounded-2xl bg-[#F8F7F5] p-3 sm:p-4">
        <div class="mb-4 flex items-center justify-between gap-2">
            <button type="button" wire:click="previousMonth" aria-label="Предыдущий месяц" class="flex size-10 shrink-0 items-center justify-center rounded-full bg-white text-[#213259]">
                <x-heroicon-o-chevron-left class="size-5" />
            </button>
            <div class="flex min-w-0 flex-col items-center gap-1">
                <h1 class="text-center text-[17px] font-semibold capitalize text-[#111]">{{ $this->calendar['label'] }}</h1>
                <button type="button" wire:click="currentMonth" class="text-[11px] font-medium text-[#315B9A] underline-offset-2 hover:underline">Текущий месяц</button>
            </div>
            <button type="button" wire:click="nextMonth" aria-label="Следующий месяц" class="flex size-10 shrink-0 items-center justify-center rounded-full bg-white text-[#213259]">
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
                            $stateClass = $this->stateClass($day['display_state']);
                            if ($day['display_state'] === 'attendance_unconfirmed' && ($day['today'] || $day['past'])) {
                                $stateClass = $day['today'] ? 'bg-[#EDF6EF] text-[#26344D]' : 'bg-[#E3F0E5] text-[#26344D]';
                            }
                            $selected = $this->selectedDate === $day['date'];
                        @endphp
                        <button
                            type="button"
                            wire:key="calendar-day-{{ $day['date'] }}"
                            wire:click="selectDate('{{ $day['date'] }}')"
                            aria-label="{{ $day['date'] }} — {{ $this->stateLabel($day['display_state']) }}{{ $day['pending'] ? ', заявка ожидает решения' : '' }}"
                            @if ($day['today']) aria-current="date" @endif
                            aria-pressed="{{ $selected ? 'true' : 'false' }}"
                            class="relative flex aspect-square min-w-0 items-center justify-center rounded-xl text-[13px] font-medium {{ $stateClass }} {{ $day['in_month'] ? '' : 'opacity-35' }} {{ $selected ? 'ring-2 ring-[#213259] ring-offset-1' : '' }} {{ $day['today'] ? 'font-bold after:absolute after:right-1 after:top-1 after:size-1 after:rounded-full after:bg-[#213259]' : '' }}"
                        >
                            {{ $day['day'] }}
                            @if (($day['request_declined'] ?? false))
                                <span class="absolute right-1 top-1 size-1.5 rounded-full bg-[#B66A6A]" aria-hidden="true"></span>
                            @endif
                            @if ($day['pending'])
                                <span class="absolute bottom-[4px] size-[4px] rounded-full bg-[#2D6494]" aria-hidden="true"></span>
                            @endif
                        </button>
                    @endforeach
                </div>
            @endforeach
        </div>
    </section>

    <section aria-label="Ежемесячный отчёт" class="mx-auto mt-4 grid max-w-lg grid-cols-2 divide-x divide-black/10 rounded-2xl border border-black/5 bg-white py-3 text-center sm:grid-cols-4">
        <div class="px-1">
            <div class="text-[19px] font-semibold text-[#A72B2B]">{{ $this->monthlyReport['regular_schedule_off_days'] }}</div>
            <div class="mx-auto max-w-24 text-[10px] leading-tight text-black/55">Выходные по графику</div>
        </div>
        <div class="px-1">
            <div class="text-[19px] font-semibold text-[#A72B2B]">{{ $this->monthlyReport['additional_day_off_days'] }}</div>
            <div class="mx-auto max-w-24 text-[10px] leading-tight text-black/55">Дополнительные выходные</div>
        </div>
        <div class="px-1">
            <div class="text-[19px] font-semibold text-[#A72B2B]">{{ $this->monthlyReport['paid_vacation_days'] }}</div>
            <div class="mx-auto max-w-24 text-[10px] leading-tight text-black/55">Оплачиваемые отпуска</div>
        </div>
        <div class="px-1">
            <div class="text-[19px] font-semibold text-[#805B00]">{{ $this->monthlyReport['unpaid_leave_days'] }}</div>
            <div class="mx-auto max-w-24 text-[10px] leading-tight text-black/55">Неоплачиваемые отгулы</div>
        </div>
        <div class="px-1">
            <div class="text-[19px] font-semibold text-[#213259]">{{ $this->monthlyReport['planned_workdays'] }}</div>
            <div class="mx-auto max-w-24 text-[10px] leading-tight text-black/55">Плановые рабочие дни</div>
        </div>
        <div class="px-1">
            <div class="text-[19px] font-semibold text-[#27683C]">{{ $this->monthlyReport['confirmed_attendance_days'] }}</div>
            <div class="mx-auto max-w-24 text-[10px] leading-tight text-black/55">Подтверждённая явка</div>
        </div>
        <div class="px-1">
            <div class="text-[19px] font-semibold text-[#26344D]">{{ $this->monthlyReport['unmarked_workdays'] }}</div>
            <div class="mx-auto max-w-24 text-[10px] leading-tight text-black/55">Дни без подтверждения явки</div>
        </div>
    </section>
    <p class="mx-auto mt-1 max-w-lg text-center text-[10px] leading-tight text-black/50">Явка и дни без отметки входят в общее число плановых рабочих дней.</p>

    <section aria-label="Обозначения" class="mx-auto mt-4 grid max-w-lg grid-cols-2 gap-x-3 gap-y-2 text-[11px] text-black/65">
        <div class="flex items-center gap-2"><span class="size-3 rounded-full bg-[#72C78B]"></span>Явка подтверждена</div>
        <div class="flex items-center gap-2"><span class="size-3 rounded-full border border-[#DCE0E5] bg-white"></span>Плановый день, явка не отмечена</div>
        <div class="flex items-center gap-2"><span class="size-3 rounded-full bg-[#E88D8D]"></span>Выходной, отпуск или дополнительный выходной</div>
        <div class="flex items-center gap-2"><span class="size-3 rounded-full bg-[#F2CD63]"></span>Неоплачиваемый отгул</div>
        <div class="col-span-2 flex items-center gap-2"><span class="size-3 rounded-full bg-[#B9BDC4]"></span>График неизвестен или дата до начала работы</div>
    </section>

    @if ($this->selectedDay)
        <section aria-live="polite" class="mx-auto mt-5 max-w-lg rounded-2xl border border-black/5 bg-white p-4">
            <h2 class="text-[16px] font-semibold text-[#111]">{{ \Carbon\Carbon::parse($this->selectedDay['date'], 'Europe/Rome')->locale('ru')->translatedFormat('j F Y') }}</h2>
            <p class="mt-1 text-[14px] {{ in_array($this->selectedDay['display_state'], ['regular_day_off', 'additional_day_off', 'approved_day_off', 'approved_paid_leave'], true) ? 'text-[#A72B2B]' : 'text-black/65' }}">
                {{ $this->stateLabel($this->selectedDay['display_state']) }}
            </p>

            @if ($this->selectedDay['display_state'] === 'attendance_unconfirmed')
                <p class="mt-1 text-[12px] text-black/55">Явка не подтверждена; это не прогул.</p>
            @elseif ($this->selectedDay['arrival'])
                <p class="mt-2 text-[13px] text-[#27683C]">
                    Явка подтверждена в {{ $this->selectedDay['arrival']['marked_at'] }}
                    @if ($this->selectedDay['arrival']['marked_by'])<span class="text-black/45"> · {{ $this->selectedDay['arrival']['marked_by'] }}</span>@endif
                </p>
            @endif

            @if ($this->canMarkArrival)
                <button type="button" wire:click="markArrival" class="mt-3 min-h-11 w-full rounded-xl bg-[#27683C] px-4 text-[14px] font-semibold text-white sm:w-auto">
                    Отметить приход сегодня
                </button>
                @error('attendance')<p role="alert" class="mt-2 text-[12px] text-red-700">{{ $message }}</p>@enderror
            @endif

            @if ($this->canEdit && $this->selectedDay['state'] === 'regular_day_off')
                <form wire:submit="moveRegularDayOff" class="mt-4 space-y-3 border-t border-black/5 pt-4">
                    <h3 class="text-[14px] font-semibold text-[#111]">Перенести выходной</h3>
                    <label class="block text-[12px] text-black/60">
                        Новая дата
                        <input type="date" wire:model="replacementDate" required class="mt-1 min-h-11 w-full rounded-xl border border-black/10 bg-white px-3 text-[14px] text-[#213259]">
                        @error('replacement_date')<span class="mt-1 block text-[12px] text-red-700">{{ $message }}</span>@enderror
                    </label>
                    <label class="block text-[12px] text-black/60">
                        Причина переноса
                        <textarea wire:model="adjustmentReason" required maxlength="1000" rows="2" class="mt-1 w-full rounded-xl border border-black/10 bg-white px-3 py-2 text-[14px] text-[#213259]"></textarea>
                        @error('reason')<span class="mt-1 block text-[12px] text-red-700">{{ $message }}</span>@enderror
                    </label>
                    @error('date')<p class="text-[12px] text-red-700">{{ $message }}</p>@enderror
                    <button type="submit" class="min-h-11 w-full rounded-xl border border-[#213259] px-4 text-[14px] font-semibold text-[#213259] sm:w-auto">
                        Сохранить перенос
                    </button>
                </form>
            @endif

            @if ($this->calendarMessage)
                <p role="status" class="mt-3 text-[13px] text-[#27683C]">{{ $this->calendarMessage }}</p>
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
                && $this->selectedDay['state'] === 'planned_work'
                && auth()->user()?->is_active
                && in_array(auth()->user()?->role, ['admin', 'supervisor'], true))
                <button type="button" wire:click="markTodayNoWork" wire:loading.attr="disabled"
                    class="mt-4 inline-flex min-h-11 items-center justify-center rounded-full bg-[#E6E8EB] px-4 text-sm font-semibold text-[#39414B] hover:bg-[#D8DCE1] disabled:opacity-50">
                    Отметить «Работа не назначена»
                </button>
                @error('no_work')<p class="mt-2 text-sm text-[#A72B2B]">{{ $message }}</p>@enderror
            @endif

            @if (! empty($this->selectedDay['sources']))
                <div class="mt-4 border-t border-black/5 pt-3">
                    <h3 class="text-[13px] font-semibold text-[#111]">История изменений</h3>
                    <ul class="mt-2 space-y-3 text-[12px] text-black/65">
                        @foreach ($this->selectedDay['sources'] as $source)
                            <li wire:key="calendar-source-{{ $source['type'] }}-{{ $source['id'] ?? $source['request_day_id'] ?? 'entry' }}">
                                @if ($source['type'] === 'manual_adjustment')
                                    <p>{{ $source['reason'] }}</p>
                                    @if ($source['operation'] === 'move_regular_day_off')
                                        <p class="mt-0.5">Выходной: {{ $source['starts_on'] }} → {{ $source['replacement_date'] }}</p>
                                    @elseif ($source['replacement_date'])
                                        <p class="mt-0.5">Исходная дата: {{ $source['starts_on'] }} · новая дата: {{ $source['replacement_date'] }}</p>
                                    @endif
                                    <p class="mt-0.5 text-black/45">
                                        {{ $source['is_reversal'] ? 'Отменил' : 'Изменил' }} {{ $source['actor_name'] ?: 'Неизвестный автор' }}
                                        @if ($source['created_at']) · {{ \Carbon\Carbon::parse($source['created_at'])->timezone('Europe/Rome')->format('d.m.Y H:i') }}@endif
                                    </p>
                                @else
                                    <p>{{ $source['type'] === 'vacation' ? 'Отпуск' : 'Заявка на выходной' }} — {{ $source['status'] }}</p>
                                    @if ($source['reviewer_name'] || $source['reviewed_at'])
                                        <p class="mt-0.5 text-black/45">{{ $source['reviewer_name'] ?: 'Проверено' }}@if ($source['reviewed_at']) · {{ \Carbon\Carbon::parse($source['reviewed_at'])->timezone('Europe/Rome')->format('d.m.Y H:i') }}@endif</p>
                                    @endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </section>
    @endif
</main>
