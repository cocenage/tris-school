<?php

use App\Models\VacationRequest;
use App\Jobs\SendTelegramNotificationJob;
use App\Models\VacationRequestDay;
use App\Services\Forms\VacationRequestTelegramService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

new class extends Component {
    public Carbon $month;

    public bool $successSheetOpen = false;

    public ?string $draftStartDate = null;
    public ?string $draftEndDate = null;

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
        $this->adminChatUrl = (string) config('services.vacation.admin_chat_url', '');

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
    $total = 3;
    $done = 0;

    if (filled($this->draftStartDate)) {
        $done++;
    }

    if (filled($this->draftEndDate)) {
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
        $this->formProgress >= 70 => 'Почти готово',
        $this->formProgress >= 30 => 'Продолжайте',
        default => 'Заполните',
    };
}

    protected function draftKey(): string
    {
        return 'vacation_request_draft_' . (Auth::id() ?: 'guest');
    }

    protected function persistDraft(): void
    {
        session()->put($this->draftKey(), [
            'comment' => $this->comment,
            'draftStartDate' => $this->draftStartDate,
            'draftEndDate' => $this->draftEndDate,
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

        $start = $this->restorableDate($draft['draftStartDate'] ?? null);
        $end = $this->restorableDate($draft['draftEndDate'] ?? null);
        if ($start && ! $this->isAlreadyRequested($start)) {
            $this->draftStartDate = $start;
            if ($end && $end >= $start && $this->conflictReason($start, $end) === null) {
                $this->draftEndDate = $end;
            }
        }
        if (($draft['draftStartDate'] ?? null) !== $this->draftStartDate
            || ($draft['draftEndDate'] ?? null) !== $this->draftEndDate) {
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

    public function closeSuccessSheet(): void
    {
        $this->successSheetOpen = false;
        $this->successMessage = null;
    }

    public function resetForm(): void
    {
        $this->draftStartDate = null;
        $this->draftEndDate = null;
        $this->comment = '';

        $this->resetErrorBag();
        $this->resetValidation();
        $this->clearDraft();
    }

    protected function requestStatusesByDate(): array
    {
        return VacationRequestDay::query()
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

    protected function conflictReason(string $startDate, string $endDate): ?array
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lt($start)) {
            return [
                'title' => 'Неверный период',
                'message' => 'Дата окончания не может быть раньше даты начала',
            ];
        }

        $requestedDates = [];

        foreach (CarbonPeriod::create($start, $end) as $periodDate) {
            $date = $periodDate->toDateString();

            if ($this->isAlreadyRequested($date)) {
                $requestedDates[] = Carbon::parse($date)->format('d.m');
            }
        }

        if (! empty($requestedDates)) {
            return [
                'title' => count($requestedDates) === 1 ? 'Дата занята' : 'Даты заняты',
                'message' => count($requestedDates) === 1
                    ? 'На ' . $requestedDates[0] . ' уже есть заявка'
                    : 'Уже есть заявки на: ' . implode(', ', $requestedDates),
            ];
        }

        return null;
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

        if ($this->draftStartDate === null) {
            if ($this->isAlreadyRequested($date)) {
                $this->showDateWarning('Дата занята', 'На '.$picked->format('d.m').' уже есть заявка.');
                return;
            }

            $this->draftStartDate = $date;
            $this->draftEndDate = null;
            $this->persistDraft();
            return;
        }

        if ($this->draftEndDate === null) {
            if ($picked->lt(Carbon::parse($this->draftStartDate)->startOfDay())) {
                if ($this->isAlreadyRequested($date)) {
                    $this->showDateWarning('Дата занята', 'На '.$picked->format('d.m').' уже есть заявка.');
                    return;
                }

                $this->draftStartDate = $date;
                $this->persistDraft();
                return;
            }

            $reason = $this->conflictReason($this->draftStartDate, $date);

            if ($reason !== null) {
                $this->showDateWarning($reason['title'], $reason['message']);
                return;
            }

            $this->draftEndDate = $date;
            $this->persistDraft();
            return;
        }

        if ($this->isAlreadyRequested($date)) {
            $this->showDateWarning('Дата занята', 'На '.$picked->format('d.m').' уже есть заявка.');
            return;
        }

        $this->draftStartDate = $date;
        $this->draftEndDate = null;
        $this->persistDraft();
    }

    protected function previewRangeForDate(string $date): array
    {
        if ($this->draftStartDate === null) {
            return [
                'selected' => false,
                'inside' => false,
                'start' => false,
                'end' => false,
            ];
        }

        $start = Carbon::parse($this->draftStartDate)->startOfDay();
        $end = $this->draftEndDate
            ? Carbon::parse($this->draftEndDate)->startOfDay()
            : null;
        $current = Carbon::parse($date)->startOfDay();

        if ($end === null) {
            return [
                'selected' => $current->equalTo($start),
                'inside' => false,
                'start' => $current->equalTo($start),
                'end' => $current->equalTo($start),
            ];
        }

        return [
            'selected' => $current->betweenIncluded($start, $end),
            'inside' => $current->gt($start) && $current->lt($end),
            'start' => $current->equalTo($start),
            'end' => $current->equalTo($end),
        ];
    }

    public function calendarDays(): array
    {
        $start = $this->month->copy()->startOfMonth()->startOfWeek(Carbon::MONDAY);
        $end = $this->month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);

        $requestStatuses = $this->requestStatuses;
        $days = [];

        while ($start->lte($end)) {
            $cursor = $start->copy();
            $date = $cursor->toDateString();

            $status = $requestStatuses[$date] ?? null;
            $preview = $this->previewRangeForDate($date);

            $days[] = [
                'date' => $date,
                'day' => $cursor->day,
                'current' => $cursor->month === $this->month->month,
                'past' => $cursor->lt(now()->startOfDay()),
                'requested' => $status === 'pending',
                'approved' => $status === 'approved',
                'rejected' => $status === 'rejected',
                ...$preview,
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

    public function clearSelectedDates(): void
    {
        $this->draftStartDate = null;
        $this->draftEndDate = null;
        $this->resetErrorBag(['draftStartDate', 'draftEndDate', 'dates']);
        $this->persistDraft();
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

    protected function selectedDaysCount(): int
    {
        if (! $this->draftStartDate) {
            return 0;
        }

        if (! $this->draftEndDate) {
            return 1;
        }

        return Carbon::parse($this->draftStartDate)
            ->startOfDay()
            ->diffInDays(Carbon::parse($this->draftEndDate)->startOfDay()) + 1;
    }

    public function submit(): void
    {
        $this->requestStatuses = $this->requestStatusesByDate();
        if (! $this->draftStartDate) {
            $this->toast(
                'warning',
                'Нет дат',
                'Сначала выбери период отпуска'
            );
            return;
        }

        if (! $this->draftEndDate) {
            $this->toast(
                'warning',
                'Период не завершён',
                'Выбери дату окончания отпуска'
            );
            return;
        }

        if (blank(trim($this->comment))) {
            $this->addError('comment', 'Напишите причину отсутствия.');

            $this->toast(
                'warning',
                'Нужна причина',
                'Напиши, почему тебе нужен отпуск'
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
            $start = Carbon::parse($this->draftStartDate)->startOfDay();
            $end = Carbon::parse($this->draftEndDate)->startOfDay();
        } catch (\Throwable) {
            $message = 'Укажите корректный период отпуска.';
            $this->addError('draftStartDate', $message);
            $this->toast('warning', 'Проверьте даты', $message);

            return;
        }

        if ($start->lt(now()->startOfDay()) || $end->lt(now()->startOfDay())) {
            $message = 'Нельзя отправить новую заявку на прошедшие даты. Выберите будущие даты.';
            $this->addError('draftStartDate', $message);
            $this->toast('warning', 'Проверьте даты', $message);

            return;
        }

        if ($end->lt($start)) {
            $message = 'Дата окончания не может быть раньше даты начала.';
            $this->addError('draftEndDate', $message);
            $this->toast('warning', 'Проверьте даты', $message);

            return;
        }

        $reason = $this->conflictReason($this->draftStartDate, $this->draftEndDate);

        if ($reason !== null) {
            $this->toast(
                'warning',
                $reason['title'],
                $reason['message'],
                4200
            );
            return;
        }

        try {
            $dates = [];

            foreach (CarbonPeriod::create($start, $end) as $day) {
                $date = $day->toDateString();

                if ($this->isAlreadyRequested($date)) {
                    $this->toast(
                        'warning',
                        'Дата занята',
                        'Некоторые даты уже были отправлены раньше'
                    );
                    return;
                }

                $dates[] = $date;
            }

            $request = DB::transaction(function () use ($dates) {
    $employee = \App\Models\User::query()->whereKey(Auth::id())->lockForUpdate()->firstOrFail();
    foreach ($dates as $date) {
        $reason = app(\App\Services\Calendar\EmployeeCalendarConflictService::class)->reason($employee, $date, 'vacation');
        if ($reason !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['form' => Carbon::parse($date)->format('d.m.Y').': '.$reason]);
        }
    }

    $request = VacationRequest::create([
        'user_id' => Auth::id(),
        'start_date' => $this->draftStartDate,
        'end_date' => $this->draftEndDate,
        'days_count' => count($dates),
        'reason' => trim($this->comment),
        'status' => 'pending',
    ]);

    if (app(\App\Services\Forms\StructuredRequestReview::class)->enabled('vacation')) {
        $request->forceFill(['telegram_review_version' => 0])->saveQuietly();
    }

    foreach ($dates as $date) {
        VacationRequestDay::create([
            'vacation_request_id' => $request->id,
            'user_id' => Auth::id(),
            'date' => $date,
            'status' => 'pending',
        ]);
    }

    activity()
        ->causedBy(Auth::user())
        ->performedOn($request)
        ->event('vacation_request_created')
        ->withProperties([
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'days_count' => count($dates),
            'dates' => $dates,
        ])
        ->log('Пользователь отправил заявку на отпуск');

    return $request;
});

            try {
                SendTelegramNotificationJob::dispatch(
                    VacationRequestTelegramService::class,
                    'sendCreated',
                    VacationRequest::class,
                    $request->id,
                )->afterCommit();
            } catch (\Throwable $e) {
                Log::error('Vacation telegram failed but request saved', [
                    'request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->draftStartDate = null;
            $this->draftEndDate = null;
            $this->comment = '';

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
            Log::error('Vacation request duplicate date error', [
                'error' => $e->getMessage(),
                'user_id' => Auth::id(),
            ]);

            $this->requestStatuses = $this->requestStatusesByDate();

            $this->toast(
                'warning',
                'Дата занята',
                'Похоже, часть дат уже успела попасть в другую заявку'
            );
        } catch (\Throwable $e) {
            Log::error('Vacation request submit error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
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
        <x-mobile.request-composer title="Заявка на отпуск">
            <x-mobile.request-calendar :month="$month" :days="$this->calendarDays()" mode="vacation" data-guide-target="vacation-period" />
            @if($draftStartDate)
                <div class="space-y-2 border-t border-[#EEEEEE] pt-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[14px] font-medium">{{ $draftEndDate ? $this->selectedDaysLabel() : 'Выберите окончание' }}</span>
                        <button type="button" wire:click="clearSelectedDates" class="tris-mobile-press text-[13px] text-[#777777]">Сбросить</button>
                    </div>
                    <div class="flex flex-wrap gap-[5px]">
                        <x-mobile.request-date-chip :label="\Carbon\Carbon::parse($draftStartDate)->locale('ru')->translatedFormat('j M').($draftEndDate ? ' – '.\Carbon\Carbon::parse($draftEndDate)->locale('ru')->translatedFormat('j M') : ' – …')" action="clearSelectedDates" />
                    </div>
                </div>
            @endif
            @error('draftStartDate')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
            @error('draftEndDate')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
            @error('dates')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
            <div class="mt-3 border-t border-[#EEEEEE] pt-4" data-guide-target="vacation-reason">
                <x-mobile.request-editor :comment="$comment" :limit="500" :rows="7" :debounce="300" label="Причина" placeholder="Укажите причину отпуска…" embedded />
            </div>
        </x-mobile.request-composer>
        @error('form')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
        <x-mobile.page-action-bar class="tris-form-actions tris-composer-actions" :back="route('page-applications')">

            <button type="submit" class="tris-action-primary" data-guide-target="vacation-submit"
                wire:key="vacation-submit-{{ $this->formReady ? 'ready' : 'incomplete' }}"
                data-form-ready="{{ $this->formReady ? 'true' : 'false' }}"
                @disabled(! $this->formReady)
                @if($this->formReady) wire:loading.attr="disabled" wire:target="submit" @endif>
                <span wire:loading.remove wire:target="submit">Отправить</span>
                <span wire:loading wire:target="submit">Отправляем…</span>
            </button>
        </x-mobile.page-action-bar>

    </form>

    <x-mobile.request-calendar-warning :title="$dateWarningTitle" ref="vacationDateWarning" model="dateWarningOpen" :message="$dateWarningMessage" />

    <x-mobile.request-success-return />

    <x-ui.guide
        guide-key="vacation-request-guide-v2"
        mode="spotlight"
        :steps="[
            ['target' => 'vacation-period', 'title' => 'Период отпуска', 'text' => 'Нажмите на дату начала, затем на дату окончания. Проверьте, что выделен весь нужный период.'],
            ['target' => 'vacation-reason', 'title' => 'Причина', 'text' => 'Кратко объясните, почему вам нужен отпуск. Указанная причина относится ко всему периоду.'],
            ['target' => 'vacation-submit', 'title' => 'Отправка', 'text' => 'Проверьте выбранный период и причину, затем нажмите «Отправить» для передачи заявки на рассмотрение.'],
        ]"
    />
</div>
