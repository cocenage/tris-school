<?php

use App\Models\SalaryQuestion;
use App\Jobs\SendTelegramNotificationJob;
use App\Services\Forms\StaffFormTelegramService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    public string $type = '';
    public string $period = '';
    public string $comment = '';
    public array $attachments = [];

    public bool $successSheetOpen = false;
    public ?string $successMessage = null;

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

public function getPeriodOptionsProperty(): array
{
    $options = [];
    $month = now('Europe/Rome')->startOfMonth();
    for ($offset = 0; $offset < 12; $offset++) {
        $date = $month->copy()->subMonthsNoOverflow($offset);
        $options[$date->format('Y-m')] = \Illuminate\Support\Str::ucfirst($date->locale('ru')->translatedFormat('F Y'));
    }
    $options['other'] = 'Другой период';

    return $options;
}

protected function periodPrefix(): string
{
    $label = $this->periodOptions[$this->period] ?? null;
    return $label ? "Расчётный период: ".$label."\n\n" : '';
}

public function getCommentLimitProperty(): int
{
    return 2000 - mb_strlen($this->periodPrefix());
}

public function getFormProgressProperty(): int
{
    $total = 2;
    $done = 0;

    if (filled($this->type)) {
        $done++;
    }

    if (mb_strlen(trim($this->comment)) >= 3) {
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

    public function removeAttachment(int $index): void
    {
        if (! isset($this->attachments[$index])) {
            return;
        }

        unset($this->attachments[$index]);
        $this->attachments = array_values($this->attachments);
    }

public function resetForm(): void
{
    $this->type = '';
    $this->period = '';
    $this->comment = '';
    $this->attachments = [];

    $this->resetErrorBag();
    $this->resetValidation();

    $this->dispatch('salary-question-clear-draft');
}

    public function closeSuccessSheet(): void
    {
        $this->successSheetOpen = false;
        $this->successMessage = null;
    }

    public function submit(): void
    {
        $this->validate([
            'type' => ['required', 'string', 'max:255'],
            'period' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys($this->periodOptions))],
            'comment' => ['required', 'string', 'min:3', 'max:'.$this->commentLimit],
            'attachments.*' => ['nullable', 'file', 'max:10240'],
        ], [
            'type.required' => 'Выберите тип вопроса.',
            'comment.required' => 'Напишите комментарий.',
            'comment.min' => 'Комментарий слишком короткий.',
            'period.in' => 'Выберите расчётный период.',
            'comment.max' => 'Максимум '.$this->commentLimit.' символов.',
            'attachments.*.max' => 'Один файл может быть максимум 10 МБ.',
        ]);

        try {
            $storedAttachments = [];

            foreach ($this->attachments as $file) {
                $storedAttachments[] = [
                    'name' => $file->getClientOriginalName(),
                    'path' => $file->store('staff-forms/salary', 'public'),
                    'mime' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ];
            }

            $record = SalaryQuestion::create([
                'user_id' => Auth::id(),
                'type' => trim($this->type),
                'comment' => $this->periodPrefix().trim($this->comment),
                'attachments' => $storedAttachments,
                'status' => 'pending',
            ]);

            activity()
    ->causedBy(Auth::user())
    ->performedOn($record)
    ->event('salary_question_created')
    ->withProperties([
        'type' => $record->type,
        'period' => $this->period ?: null,
        'attachments_count' => count($storedAttachments),
    ])
    ->log('Пользователь отправил вопрос по зарплате');

            try {
                SendTelegramNotificationJob::dispatch(
                    StaffFormTelegramService::class,
                    'sendSalaryQuestion',
                    SalaryQuestion::class,
                    $record->id,
                )->afterCommit();
            } catch (\Throwable $e) {
                Log::error('Salary question telegram failed but record saved', [
                    'record_id' => $record->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->resetForm();

            $this->successMessage = $this->buildSuccessMessage();
            $this->successSheetOpen = true;
        } catch (\Throwable $e) {
            Log::error('Salary question submit error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'user_id' => Auth::id(),
            ]);

            $this->addError('form', 'Не получилось отправить форму. Попробуйте ещё раз.');

            $this->toast(
                'error',
                'Ошибка отправки',
                'Попробуйте ещё раз через пару минут',
                5000
            );
        }
    }
};

?>

<x-slot:header><div class="hidden"></div></x-slot:header>

<div class="tris-request-form min-h-full bg-[#F5F5F5] px-5 pt-[42px] pb-8 text-[#2A1F1A]"
    x-data="{
        storageKey: 'salary-question-draft',
        init() {
            try {
                const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
                if (draft?.type) $wire.$set('type', draft.type, false);
                if (draft?.period) $wire.$set('period', draft.period, false);
                if (draft?.comment) $wire.$set('comment', draft.comment, false);
            } catch(e) {}
            this.$watch('$wire.type', () => this.saveDraft());
            this.$watch('$wire.period', () => this.saveDraft());
            this.$watch('$wire.comment', () => this.saveDraft());
        },
        saveDraft() {
            try {
                if (!$wire.type && !$wire.period && !$wire.comment) { this.clearDraft(); return; }
                localStorage.setItem(this.storageKey, JSON.stringify({type:$wire.type,period:$wire.period,comment:$wire.comment,savedAt:Date.now()}));
            } catch(e) {}
        },
        clearDraft() { try { localStorage.removeItem(this.storageKey); } catch(e) {} }
    }" x-on:salary-question-clear-draft.window="clearDraft()">
    @php
        $salaryPlaceholder = match($type) {
            'Не пришла зарплата', 'Не пришёл аванс' => 'Укажите, когда ожидали выплату…',
            'Неправильная сумма' => 'Укажите ожидаемую и полученную сумму…',
            'Вопрос по бонусу / премии' => 'Расскажите, о какой премии идёт речь…',
            'Вопрос по удержанию' => 'Расскажите, какое удержание хотите уточнить…',
            default => 'Опишите ситуацию…',
        };
    @endphp
    <form id="tris-salary-form" wire:submit="submit" class="mx-auto max-w-[640px]">
        <x-mobile.request-form-header type="salary" title="Вопрос по зарплате" description="Выберите тему и расчётный период, затем опишите ситуацию." />
        <div class="space-y-6">
            <x-mobile.request-topic :options="['Не пришла зарплата', 'Не пришёл аванс', 'Неправильная сумма', 'Вопрос по бонусу / премии', 'Вопрос по удержанию', 'Другое']" :selected="$type" />
            <section>
                <label for="salary-period" class="mb-3 block text-[16px] font-semibold tracking-[-0.02em] text-[#2A1F1A]">Расчётный период</label>
                <div class="relative flex min-h-14 items-center rounded-[20px] bg-white">
                    <select id="salary-period" wire:model.live="period" class="min-h-14 w-full appearance-none rounded-[20px] border-0 bg-transparent bg-none py-3 pl-4 pr-12 text-[15px] text-[#2A1F1A] focus:ring-1 focus:ring-[#D0CBC8]" style="font-family:inherit">
                        <option value="">Выберите период</option>
                        @foreach($this->periodOptions as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <x-heroicon-o-chevron-down class="pointer-events-none absolute right-4 size-[18px] text-[#777777]"/>
                </div>
                @error('period')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
            </section>
            <x-mobile.request-editor :comment="$comment" :attachments="$attachments" :limit="$this->commentLimit" :placeholder="$salaryPlaceholder" label="Сообщение" :debounce="250" />
        </div>
        @error('form')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
        <x-mobile.page-action-bar class="tris-form-actions" :back="route('page-applications')">
            <button type="button" wire:click="resetForm" wire:loading.attr="disabled" wire:target="submit,attachments" class="tris-action-back tris-mobile-press" aria-label="Сбросить" title="Сбросить"><x-heroicon-o-arrow-path class="size-5"/></button>
            <button type="submit" form="tris-salary-form" class="tris-action-primary" data-guide-target="submit"
                @disabled(! $this->formReady)
                wire:loading.attr="disabled" wire:target="submit,attachments">
                <span wire:loading.remove wire:target="submit">Отправить заявку</span>
                <span wire:loading wire:target="submit">Отправляем…</span>
            </button>
        </x-mobile.page-action-bar>

    </form>


    <x-mobile.request-success :message="$successMessage" />

    <x-ui.guide
        guide-key="salary-question-guide-v1"
        :steps="[
            ['title' => 'Вопрос по зарплате', 'text' => 'Выберите тему и расчётный период, подробно опишите вопрос и при необходимости приложите файл.'],
            ['title' => 'Опишите ситуацию', 'text' => 'Укажите даты, суммы или другие детали, которые помогут быстрее разобраться.'],
            ['title' => 'Отправьте обращение', 'text' => 'Проверьте данные и нажмите «Отправить». Ответ появится после рассмотрения.'],
        ]"
    />
</div>
