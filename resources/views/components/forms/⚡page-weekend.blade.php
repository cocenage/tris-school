<?php

use App\Models\DayOffRequest;
use App\Models\DayOffRequestDay;
use App\Jobs\SendTelegramNotificationJob;
use App\Services\Forms\DayOffRequestTelegramService;
use App\Services\Calendar\CalendarEventsService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

new class extends Component {
    public Carbon $month;

    public bool $policyModalOpen = false;
    public bool $peakModalOpen = false;
    public bool $successSheetOpen = false;
    #[\Livewire\Attributes\Locked]
    public ?string $policyModalDate = null;

    #[\Livewire\Attributes\Locked]
    public array $confirmedMandatoryDates = [];

    public ?string $draftStartDate = null;
    public ?string $peakModalDate = null;

    public array $ranges = [];
    public string $comment = '';
    public ?string $successMessage = null;

    #[\Livewire\Attributes\Locked]
    public array $requestStatuses = [];

    #[\Livewire\Attributes\Locked]
    public string $adminChatUrl = '';

    public function mount(): void
    {
        Carbon::setLocale('ru');

        $this->month = now()->startOfMonth();
        $this->adminChatUrl = (string) (config('services.day_off.admin_chat_url') ?: 'https://t.me/Tris_Admin_Tetiana');

        $this->requestStatuses = $this->requestStatusesByDate();
        $this->restoreDraft();
    }

    protected function toast(
        string $type,
        string $title,
        string $message = '',
        int $duration = 3500,
    ): void {
        $this->dispatch(
            'toast',
            type: $type,
            title: $title,
            message: $message,
            duration: $duration,
        );
    }

public function getFormProgressProperty(): int
{
    $total = 2;
    $done = 0;

    if (! empty($this->ranges)) {
        $done++;
    }

    if (mb_strlen(trim($this->comment)) >= 5 && mb_strlen(trim($this->comment)) <= 500) {
        $done++;
    }

    return (int) round(($done / $total) * 100);
}

public function getFormReadyProperty(): bool
{
    return $this->formProgress >= 100;
}

public function getFormButtonTextProperty(): string
{
    return match (true) {
        $this->formProgress >= 100 => 'Отправить',
        ! empty($this->ranges) && mb_strlen(trim($this->comment)) < 5 => 'Опишите причину',
        empty($this->ranges) => 'Выбери дату',
        default => 'Заполните',
    };
}

    protected function draftKey(): string
    {
        return 'day_off_request_draft_' . (Auth::id() ?: 'guest');
    }

    protected function persistDraft(): void
    {
        session()->put($this->draftKey(), [
            'ranges' => $this->ranges,
            'confirmedMandatoryDates' => $this->confirmedMandatoryDates,
            'comment' => $this->comment,
            'draftStartDate' => $this->draftStartDate,
            'month' => $this->month->toDateString(),
        ]);
    }

    protected function restoreDraft(): void
    {
        $draft = session()->get($this->draftKey());

        if (! is_array($draft)) {
            return;
        }

        $this->comment = (string) ($draft['comment'] ?? '');

        $this->confirmedMandatoryDates = array_values(array_filter((array) ($draft['confirmedMandatoryDates'] ?? []), fn ($date) => $this->restorableDate($date) !== null));

        // Revalidate against current calendar policy and existing requests.
        $changed = false;
        foreach ((array) ($draft['ranges'] ?? []) as $range) {
            $start = $this->restorableDate($range['start'] ?? null);
            $end = $this->restorableDate($range['end'] ?? null);
            if (! $start || ! $end || $end < $start || $this->rangeConflictReason($start, $end) !== null) {
                $changed = true;
                continue;
            }
            $mandatory = false;
            foreach (CarbonPeriod::create($start, $end) as $day) {
                if ($this->isMandatoryWorkday($day->toDateString()) && ! in_array($day->toDateString(), $this->confirmedMandatoryDates, true)) {
                    $mandatory = true;
                    break;
                }
            }
            if ($mandatory) {
                $changed = true;
                continue;
            }
            $this->ranges[] = ['start' => $start, 'end' => $end];
        }
        // The current weekend picker selects individual dates, not an open range.
        $this->draftStartDate = null;
        if ($changed) {
            $this->toast('warning', 'Проверьте даты', 'Некоторые даты черновика больше недоступны.');
        }


        if (! empty($draft['month'])) {
            try {
                $this->month = Carbon::parse($draft['month'])->startOfMonth()->max(now()->startOfMonth());
            } catch (\Throwable $e) {
                $this->month = now()->startOfMonth();
            }
        }
        $this->persistDraft();
    }

    protected function restorableDate(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
            return $date && $date->toDateString() === $value && ! $date->lt(now()->startOfDay())
                ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    protected function clearDraft(): void
    {
        session()->forget($this->draftKey());
    }

    public function updatedComment(): void
    {
        $this->persistDraft();
    }

    public function prevMonth(): void
    {
        if ($this->month->lte(now()->startOfMonth())) {
            return;
        }
        $this->month = $this->month->copy()->subMonth()->startOfMonth();
        $this->persistDraft();
    }

    public function nextMonth(): void
    {
        $this->month = $this->month->copy()->addMonth()->startOfMonth();
        $this->persistDraft();
    }

    public function closePolicyModal(): void
    {
        $this->policyModalOpen = false;
        $this->policyModalDate = null;
    }

    public function confirmMandatoryDate(): void
    {
        if (! $this->policyModalOpen || $this->policyModalDate === null) {
            return;
        }

        $date = Carbon::createFromFormat('!d.m.Y', $this->policyModalDate)->toDateString();
        $this->closePolicyModal();

        if ($this->restorableDate($date) === null || ! $this->isMandatoryWorkday($date)) {
            return;
        }

        if ($this->isAlreadyRequested($date) || $this->isPeakDay($date)) {
            $this->showDateWarning('Дата недоступна', 'Выберите другую дату.');
            return;
        }

        $conflict = app(\App\Services\Calendar\EmployeeCalendarConflictService::class)->reason(Auth::user(), $date, 'day_off');
        if ($conflict !== null) {
            $this->showDateWarning('Дата недоступна', $conflict);
            return;
        }

        $this->confirmedMandatoryDates = array_values(array_unique([...$this->confirmedMandatoryDates, $date]));
        if ($this->findRangeIndexByDate($date) === null) {
            $this->ranges[] = ['start' => $date, 'end' => $date];
        }
        $this->resetErrorBag('ranges');
        $this->persistDraft();
    }

    public function closePeakModal(): void
    {
        $this->peakModalOpen = false;
        $this->peakModalDate = null;
    }

    public function clearSelectedDates(): void
    {
        $this->ranges = [];
        $this->confirmedMandatoryDates = [];
        $this->draftStartDate = null;
        $this->resetErrorBag('ranges');
        $this->persistDraft();
    }

    protected function selectedDaysCount(): int
    {
        return collect($this->ranges)->sum(fn ($range) => (int) Carbon::parse($range['start'])->diffInDays(Carbon::parse($range['end'])) + 1);
    }

    protected function selectedDaysLabel(): string
    {
        $count = $this->selectedDaysCount();
        return $count.' '.match (true) {
            $count % 10 === 1 && $count % 100 !== 11 => 'день',
            in_array($count % 10, [2, 3, 4], true) && ! in_array($count % 100, [12, 13, 14], true) => 'дня',
            default => 'дней',
        };
    }

    public function closeSuccessSheet(): void
    {
        $this->successSheetOpen = false;
        $this->successMessage = null;
    }

    public function resetForm(): void
    {
        $this->ranges = [];
        $this->confirmedMandatoryDates = [];
        $this->comment = '';
        $this->draftStartDate = null;
        $this->policyModalOpen = false;
        $this->peakModalOpen = false;
        $this->peakModalDate = null;
        $this->policyModalDate = null;

        $this->resetErrorBag();
        $this->resetValidation();
        $this->clearDraft();
    }

    protected function requestStatusesByDate(): array
    {
        return DayOffRequestDay::query()
            ->where('user_id', Auth::id())
            ->get(['date', 'status'])
            ->mapWithKeys(fn ($item) => [
                Carbon::parse($item->date)->toDateString() => $item->status,
            ])
            ->all();
    }

    protected function isAlreadyRequested(string $date): bool
    {
        return array_key_exists($date, $this->requestStatuses);
    }

    protected function isInsideExistingRange(string $date, ?int $ignoreIndex = null): bool
    {
        $current = Carbon::parse($date)->startOfDay();

        foreach ($this->ranges as $index => $range) {
            if ($ignoreIndex !== null && $index === $ignoreIndex) {
                continue;
            }

            $start = Carbon::parse($range['start'])->startOfDay();
            $end = Carbon::parse($range['end'])->startOfDay();

            if ($current->betweenIncluded($start, $end)) {
                return true;
            }
        }

        return false;
    }

    protected function isMandatoryWorkday(string $date): bool
    {
        $day = Carbon::parse($date);
        return $day->isSunday() || $day->isMonday();
    }

    protected function isPeakDay(string $date): bool
    {
        return app(CalendarEventsService::class)->isPeakDay(Carbon::parse($date));
    }

    protected function peakDatesForRange(Carbon $start, Carbon $end): array
    {
        return app(CalendarEventsService::class)
            ->getPeakDatesForRange($start, $end)
            ->flip()
            ->all();
    }

    protected function findRangeIndexByDate(string $date): ?int
    {
        $current = Carbon::parse($date)->startOfDay();

        foreach ($this->ranges as $index => $range) {
            $start = Carbon::parse($range['start'])->startOfDay();
            $end = Carbon::parse($range['end'])->startOfDay();

            if ($current->betweenIncluded($start, $end)) {
                return $index;
            }
        }

        return null;
    }

    protected function rangeConflictReason(string $startDate, string $endDate, ?int $ignoreIndex = null): ?array
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lt($start)) {
            return null;
        }

        $peakDates = [];
        $requestedDates = [];
        $selectedDates = [];
        $peakDateSet = $this->peakDatesForRange($start, $end);

        foreach (CarbonPeriod::create($start, $end) as $periodDate) {
            $date = $periodDate->toDateString();

            if (isset($peakDateSet[$date])) {
                $peakDates[] = Carbon::parse($date)->format('d.m');
                continue;
            }

            if ($this->isAlreadyRequested($date)) {
                $requestedDates[] = Carbon::parse($date)->format('d.m');
                continue;
            }

            if ($this->isInsideExistingRange($date, $ignoreIndex)) {
                $selectedDates[] = Carbon::parse($date)->format('d.m');
            }
        }

        if (! empty($peakDates)) {
            return [
                'title' => 'Пиковая дата недоступна',
                'message' => 'В диапазон попадают даты пиковой нагрузки: ' . implode(', ', $peakDates),
            ];
        }

        if (! empty($requestedDates)) {
            return [
                'title' => count($requestedDates) === 1 ? 'Дата занята' : 'Даты заняты',
                'message' => count($requestedDates) === 1
                    ? 'На ' . $requestedDates[0] . ' уже есть заявка'
                    : 'Уже есть заявки на: ' . implode(', ', $requestedDates),
            ];
        }

        if (! empty($selectedDates)) {
            return [
                'title' => 'Уже выбрано',
                'message' => count($selectedDates) === 1
                    ? 'Дата ' . $selectedDates[0] . ' уже входит в другой диапазон'
                    : 'Эти даты уже входят в другой диапазон',
            ];
        }

        return null;
    }

    protected function previewRangeForDate(string $date): array
    {
        if ($this->draftStartDate === null) {
            return [
                'preview_start' => false,
                'preview_inside' => false,
                'preview_end' => false,
                'preview_invalid' => false,
            ];
        }

        $start = Carbon::parse($this->draftStartDate)->startOfDay();
        $current = Carbon::parse($date)->startOfDay();

        if ($current->lt($start)) {
            return [
                'preview_start' => false,
                'preview_inside' => false,
                'preview_end' => false,
                'preview_invalid' => false,
            ];
        }

        if ($current->equalTo($start)) {
            return [
                'preview_start' => true,
                'preview_inside' => false,
                'preview_end' => false,
                'preview_invalid' => false,
            ];
        }

        $conflict = $this->rangeConflictReason($this->draftStartDate, $date);

        if ($conflict !== null) {
            return [
                'preview_start' => false,
                'preview_inside' => false,
                'preview_end' => false,
                'preview_invalid' => true,
            ];
        }

        return [
            'preview_start' => false,
            'preview_inside' => true,
            'preview_end' => true,
            'preview_invalid' => false,
        ];
    }

    public function removeRange(int $index): void
    {
        if (! isset($this->ranges[$index])) {
            return;
        }

        $removed = $this->ranges[$index];
        $this->confirmedMandatoryDates = array_values(array_filter($this->confirmedMandatoryDates, fn ($date) => $date < $removed['start'] || $date > $removed['end']));
        unset($this->ranges[$index]);
        $this->ranges = array_values($this->ranges);
        $this->persistDraft();
    }

    public bool $dateWarningOpen = false;
    public string $dateWarningTitle = '';
    public string $dateWarningMessage = '';

    protected function showDateWarning(string $title, string $message): void
    {
        $this->dateWarningTitle = $title;
        $this->dateWarningMessage = $message;
        $this->dateWarningOpen = true;
    }

    public function selectDate(string $date): void
    {
        $picked = Carbon::parse($date)->startOfDay();

        if ($picked->lt(now()->startOfDay())) {
            $this->showDateWarning('Прошедшая дата', 'Нельзя оформить заявку на прошедшую дату.');
            return;
        }

        $this->resetErrorBag('ranges');

        if ($this->isAlreadyRequested($date)) {
            $this->showDateWarning('Дата занята', 'На '.$picked->format('d.m').' уже есть заявка.');

            return;
        }

        $existingRangeIndex = $this->findRangeIndexByDate($date);

        if ($existingRangeIndex !== null) {
            $this->removeRange($existingRangeIndex);

            return;
        }

        $conflict = app(\App\Services\Calendar\EmployeeCalendarConflictService::class)->reason(Auth::user(), $date, 'day_off');
        if ($conflict !== null) {
            $this->showDateWarning('Дата недоступна', $conflict);
            return;
        }

        if ($this->isPeakDay($date)) {
            $this->peakModalDate = Carbon::parse($date)->format('d.m.Y');
            $this->peakModalOpen = true;

            return;
        }

        if ($this->isMandatoryWorkday($date)) {
            $this->policyModalDate = $picked->format('d.m.Y');
            $this->policyModalOpen = true;
            return;
        }

        $this->ranges[] = [
            'start' => $date,
            'end' => $date,
        ];

        $this->draftStartDate = null;

        $this->persistDraft();
    }

    public function calendarDays(): array
    {
        $start = $this->month->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY);
        $end = $this->month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);

        $requestStatuses = $this->requestStatuses;
        $peakDates = $this->peakDatesForRange(
            $start->copy()->startOfDay(),
            $end->copy()->endOfDay(),
        );
        $days = [];

        while ($start->lte($end)) {
            $cursor = $start->copy();
            $date = $cursor->toDateString();

            $selected = $this->findRangeIndexByDate($date) !== null;
            $status = $requestStatuses[$date] ?? null;

            $days[] = [
                'date' => $date,
                'day' => $cursor->day,
                'current' => $cursor->month === $this->month->month,
                'past' => $cursor->lt(now()->startOfDay()),

                'selected' => $selected,
                'inside' => false,
                'start' => $selected,
                'end' => $selected,
                'draft_start' => false,

                'requested' => $status === 'pending',
                'approved' => $status === 'approved',
                'rejected' => $status === 'rejected',
                'mandatory' => $status === null && $this->isMandatoryWorkday($date),
                'peak' => $status === null && isset($peakDates[$date]),

                'preview_start' => false,
                'preview_inside' => false,
                'preview_end' => false,
                'preview_invalid' => false,
            ];

            $start->addDay();
        }

        return $days;
    }

    protected function buildSuccessMessage(): string
    {
        $now = now()->setTimezone(config('app.timezone'));

        $start = $now->copy()->setTime(10, 0);
        $end = $now->copy()->setTime(18, 0);

        if ($now->between($start, $end)) {
            return 'Ответ ожидайте сегодня с 10:00 до 18:00';
        }

        if ($now->greaterThan($end)) {
            return 'Мы получили её после окончания рабочего дня. Ответ ожидайте завтра с 10:00 до 18:00';
        }

        return 'Ответ ожидайте сегодня с 10:00 до 18:00';
    }

    public function submit(): void
    {
        $this->requestStatuses = $this->requestStatusesByDate();
        $this->policyModalDate = null;

        if (empty($this->ranges)) {
            $this->toast(
                'warning',
                'Нет дат',
                'Сначала выбери хотя бы один день'
            );
            return;
        }

        if (blank(trim($this->comment))) {
            $this->addError('comment', 'Напишите причину отсутствия.');

            $this->toast(
                'warning',
                'Нужна причина',
                'Напиши, почему тебе нужен выходной'
            );
            return;
        }

        if (mb_strlen(trim($this->comment)) < 5) {
            $this->addError('comment', 'Причина должна быть чуть подробнее.');

            $this->toast(
                'warning',
                'Слишком коротко',
                'Опиши причину чуть подробнее'
            );
            return;
        }

        if (mb_strlen(trim($this->comment)) > 500) {
            $this->addError('comment', 'Максимум 500 символов.');

            $this->toast(
                'warning',
                'Слишком длинно',
                'Максимум 500 символов'
            );
            return;
        }

        try {
            $dates = [];

            $peakDates = [];

            foreach ($this->ranges as $range) {
                $rangeStart = Carbon::parse($range['start'])->startOfDay();
                $rangeEnd = Carbon::parse($range['end'])->startOfDay();

                if ($rangeStart->lt(now()->startOfDay()) || $rangeEnd->lt(now()->startOfDay())) {
                    $message = 'Нельзя отправить новую заявку на прошедшие даты. Выберите будущие даты.';
                    $this->addError('ranges', $message);
                    $this->toast('warning', 'Проверьте даты', $message);

                    return;
                }

                if ($rangeEnd->lt($rangeStart)) {
                    $message = 'Дата окончания не может быть раньше даты начала.';
                    $this->addError('ranges', $message);
                    $this->toast('warning', 'Проверьте даты', $message);

                    return;
                }

                $peakDateSet = $this->peakDatesForRange($rangeStart, $rangeEnd);

                foreach (CarbonPeriod::create($rangeStart, $rangeEnd) as $day) {
                    $date = $day->toDateString();

                    if ($this->isAlreadyRequested($date)) {
                        $this->toast(
                            'warning',
                            'Дата занята',
                            'Некоторые даты уже были отправлены раньше'
                        );
                        return;
                    }

                    if (isset($peakDateSet[$date])) {
                        $peakDates[] = Carbon::parse($date)->format('d.m.Y');
                        continue;
                    }

                    $dates[] = $date;
                }
            }

            if (! empty($peakDates)) {
                $message = 'Недоступные даты пиковой нагрузки: ' . implode(', ', array_unique($peakDates));
                $this->addError('ranges', $message);
                $this->toast('warning', 'Заявка не отправлена', $message);

                return;
            }

            $dates = array_values(array_unique($dates));
            sort($dates);

            $mandatoryDate = collect($dates)->first(fn (string $date) => $this->isMandatoryWorkday($date) && ! in_array($date, $this->confirmedMandatoryDates, true));
            if ($mandatoryDate !== null) {
                $this->policyModalDate = Carbon::parse($mandatoryDate)->format('d.m.Y');
                $this->policyModalOpen = true;
                $this->addError('ranges', 'Подтвердите предварительное согласование выходного с супервайзером.');
                return;
            }

            $request = DB::transaction(function () use ($dates) {
    $employee = \App\Models\User::query()->whereKey(Auth::id())->lockForUpdate()->firstOrFail();
    foreach ($dates as $date) {
        $reason = app(\App\Services\Calendar\EmployeeCalendarConflictService::class)->reason($employee, $date, 'day_off');
        if ($reason !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['form' => Carbon::parse($date)->format('d.m.Y').': '.$reason]);
        }
    }

    $request = DayOffRequest::create([
        'user_id' => Auth::id(),
        'reason' => trim($this->comment),
        'status' => 'pending',
    ]);

    foreach ($dates as $date) {
        DayOffRequestDay::create([
            'day_off_request_id' => $request->id,
            'user_id' => Auth::id(),
            'date' => $date,
            'status' => 'pending',
        ]);
    }

    activity()
        ->causedBy(Auth::user())
        ->performedOn($request)
        ->event('day_off_request_created')
        ->withProperties([
            'days_count' => count($dates),
            'dates' => $dates,
        ])
        ->log('Пользователь отправил заявку на выходной');

    return $request;
});

            try {
                SendTelegramNotificationJob::dispatch(
                    DayOffRequestTelegramService::class,
                    'sendCreated',
                    DayOffRequest::class,
                    $request->id,
                )->afterCommit();
            } catch (\Throwable $e) {
                Log::error('Telegram failed but request saved', [
                    'request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->ranges = [];
        $this->confirmedMandatoryDates = [];
            $this->draftStartDate = null;
            $this->comment = '';
            $this->policyModalDate = null;

            $this->resetErrorBag();
            $this->resetValidation();
            $this->clearDraft();

            $this->requestStatuses = $this->requestStatusesByDate();

            $this->successMessage = $this->buildSuccessMessage();
            $this->successSheetOpen = true;
        } catch (\Illuminate\Validation\ValidationException $e) {
            $message = $e->validator->errors()->first();
            $this->addError('form', $message);
            $this->toast('warning', 'Заявка не отправлена', $message);
        } catch (QueryException $e) {
            Log::error('Day off request duplicate date error', [
                'error' => $e->getMessage(),
                'ranges' => $this->ranges,
                'user_id' => Auth::id(),
            ]);

            $this->requestStatuses = $this->requestStatusesByDate();

            $this->toast(
                'warning',
                'Дата занята',
                'Похоже, часть дат уже успела попасть в другую заявку'
            );
        } catch (\Throwable $e) {
            Log::error('Day off request submit error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'ranges' => $this->ranges,
                'user_id' => Auth::id(),
            ]);

            $this->addError('form', 'Произошла ошибка при отправке. Пожалуйста, попробуйте позже.');

            $this->toast(
                'error',
                'Не получилось отправить',
                'Попробуй ещё раз через пару минут',
                5000
            );
        }
    }
};

?>

<x-slot:header><div class="hidden"></div></x-slot:header>

<div class="tris-request-form min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]" x-data="{}">
    <form wire:submit="submit" class="mx-auto max-w-[640px]">
        <x-mobile.request-composer title="Запрос выходного">
            <x-mobile.request-calendar :month="$month" :days="$this->calendarDays()" mode="weekend" data-guide-target="calendar" />
            @if($this->selectedDaysCount() > 0)
                <div class="space-y-2 border-t border-[#EEEEEE] pt-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[14px] font-medium">{{ $this->selectedDaysLabel() }}</span>
                        <button type="button" wire:click="clearSelectedDates" class="tris-mobile-press text-[13px] text-[#777777]">Сбросить</button>
                    </div>
                    <div class="flex flex-wrap gap-[5px]">
                        @foreach(collect($ranges)->sortBy('start') as $index => $range)
                            <x-mobile.request-date-chip wire:key="selected-date-{{ $range['start'] }}" :label="\Carbon\Carbon::parse($range['start'])->locale('ru')->translatedFormat('j M').($range['end'] !== $range['start'] ? ' – '.\Carbon\Carbon::parse($range['end'])->locale('ru')->translatedFormat('j M') : '')" :action="'removeRange('.$index.')'" />
                        @endforeach
                    </div>
                </div>
            @endif
            @error('ranges')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
            <div class="mt-3 border-t border-[#EEEEEE] pt-4" data-guide-target="reason">
                <x-mobile.request-editor :comment="$comment" :limit="500" :rows="7" :debounce="300" label="Причина" placeholder="Почему нужен выходной?" embedded />
            </div>
        </x-mobile.request-composer>
        @error('form')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
        <x-mobile.page-action-bar class="tris-form-actions tris-composer-actions" :back="route('page-applications')">

            <button type="submit" class="tris-action-primary" data-guide-target="submit"

                wire:key="weekend-submit-{{ $this->formReady ? 'ready' : 'incomplete' }}"
                data-form-ready="{{ $this->formReady ? 'true' : 'false' }}"
                @disabled(! $this->formReady)
                @if($this->formReady) wire:loading.attr="disabled" wire:target="submit" @endif>
                <span wire:loading.remove wire:target="submit">Отправить</span>
                <span wire:loading wire:target="submit">Отправляем…</span>
            </button>
        </x-mobile.page-action-bar>

    </form>

    <x-mobile.request-calendar-warning title="Обязательный рабочий день" ref="mandatoryWorkday" model="policyModalOpen"
         :message="'Выходной'.($policyModalDate ? ' на '.$policyModalDate : '').' возможен только в исключительных случаях. Перед отправкой заявки согласуйте его с супервайзером.'" :admin-url="$adminChatUrl" confirm-action="confirmMandatoryDate" confirm-label="Согласовано, выбрать дату" />

    <x-mobile.request-calendar-warning :title="$dateWarningTitle" ref="weekendDateWarning" model="dateWarningOpen" :message="$dateWarningMessage" />

    <x-mobile.request-success-return />

    <x-mobile.request-calendar-warning title="Пиковая нагрузка" ref="peakWorkday" model="peakModalOpen"
        :message="'На '.($peakModalDate ?? 'этот день').' ожидается высокая загрузка. Выберите другую дату или напишите администратору.'" :admin-url="$adminChatUrl" />

<x-ui.guide guide-key="day-off-request-guide-v5" mode="spotlight" :steps="[
    ['target' => 'calendar', 'title' => 'Календарь', 'text' => 'В одной заявке можно выбрать сразу несколько выходных. Нажимайте на каждую нужную дату отдельно — она добавится к заявке. Повторное нажатие снимет выбор даты. Воскресенье и понедельник требуют предварительного согласования с супервайзером.'],
    ['target' => 'reason', 'title' => 'Причина', 'text' => 'Теперь укажите, почему вам необходимы выходные. Одна причина относится ко всей заявке с выбранными датами.'],
    ['target' => 'submit', 'title' => 'Отправка', 'text' => 'Проверьте выбранные даты и причину. После отправки все даты попадут в одну заявку на рассмотрение.'],
]" />
</div>
