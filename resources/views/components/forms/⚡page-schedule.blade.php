<?php

use App\Models\ScheduleQuestion;
use App\Jobs\SendTelegramNotificationJob;
use App\Services\Forms\StaffFormTelegramService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component {
    use WithFileUploads;

    public string $type = '';
    public string $comment = '';
    public array $attachments = [];
    public array $newAttachments = [];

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

    public function updatedNewAttachments(): void
    {
        if (empty($this->newAttachments)) {
            return;
        }

        try {
            $this->validate([
                'newAttachments.*' => ['required', 'file', 'max:10240'],
            ], [
                'newAttachments.*.max' => 'Один файл может быть максимум 10 МБ.',
            ]);

            $this->attachments = array_values(array_merge($this->attachments, $this->newAttachments));
        } finally {
            $this->newAttachments = [];
        }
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
    $this->comment = '';
    $this->attachments = [];
    $this->newAttachments = [];

    $this->resetErrorBag();
    $this->resetValidation();

    $this->dispatch('schedule-question-clear-draft');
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
            'comment' => ['required', 'string', 'min:3', 'max:2000'],
            'attachments.*' => ['nullable', 'file', 'max:10240'],
        ], [
            'type.required' => 'Выберите тип вопроса.',
            'comment.required' => 'Напишите комментарий.',
            'comment.min' => 'Комментарий слишком короткий.',
            'comment.max' => 'Максимум 2000 символов.',
            'attachments.*.max' => 'Один файл может быть максимум 10 МБ.',
        ]);

        try {
            $storedAttachments = [];

            foreach ($this->attachments as $file) {
                $storedAttachments[] = [
                    'name' => $file->getClientOriginalName(),
                    'path' => $file->store('staff-forms/schedule', 'public'),
                    'mime' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ];
            }

            $record = ScheduleQuestion::create([
                'user_id' => Auth::id(),
                'type' => trim($this->type),
                'comment' => trim($this->comment),
                'attachments' => $storedAttachments,
                'status' => 'pending',
            ]);

            activity()
    ->causedBy(Auth::user())
    ->performedOn($record)
    ->event('schedule_question_created')
    ->withProperties([
        'type' => $record->type,
        'attachments_count' => count($storedAttachments),
    ])
    ->log('Пользователь отправил вопрос по графику');

            try {
                SendTelegramNotificationJob::dispatch(
                    StaffFormTelegramService::class,
                    'sendScheduleQuestion',
                    ScheduleQuestion::class,
                    $record->id,
                )->afterCommit();
            } catch (\Throwable $e) {
                Log::error('Schedule question telegram failed but record saved', [
                    'record_id' => $record->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->resetForm();

            $this->successMessage = $this->buildSuccessMessage();
            $this->successSheetOpen = true;
        } catch (\Throwable $e) {
            Log::error('Schedule question submit error', [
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
        storageKey: 'schedule-question-draft',
        init() {
            try {
                const draft = JSON.parse(localStorage.getItem(this.storageKey) || 'null');
                if (draft?.type) $wire.$set('type', draft.type, false);
                if (draft?.comment) $wire.$set('comment', draft.comment, false);
            } catch(e) {}
            this.$watch('$wire.type', () => this.saveDraft());
            this.$watch('$wire.comment', () => this.saveDraft());
        },
        saveDraft() {
            try {
                if (!$wire.type && !$wire.comment) { this.clearDraft(); return; }
                localStorage.setItem(this.storageKey, JSON.stringify({type:$wire.type,comment:$wire.comment,savedAt:Date.now()}));
            } catch(e) {}
        },
        clearDraft() { try { localStorage.removeItem(this.storageKey); } catch(e) {} }
    }" x-on:schedule-question-clear-draft.window="clearDraft()">
    <form wire:submit="submit" class="mx-auto max-w-[640px]">
        <x-mobile.request-composer title="Вопрос по графику">
            <x-mobile.request-composer-topics :options="['Не могу выйти', 'Хочу поменять смену', 'Вопрос по расписанию', 'Хочу больше смен', 'Хочу меньше смен', 'Другое']" :selected="$type" />
            <div class="pt-4">
                <x-mobile.request-editor :comment="$comment" :attachments="$attachments" label="Сообщение" placeholder="Укажите даты, смены и что нужно изменить…" :rows="7" :debounce="250" embedded />
            </div>
        </x-mobile.request-composer>
        @error('form')<p class="tris-form-error" role="alert">{{ $message }}</p>@enderror
        <x-mobile.page-action-bar class="tris-form-actions tris-composer-actions" :back="route('page-applications')">

            <button type="submit" class="tris-action-primary" data-guide-target="submit"
                @disabled(! $this->formReady)
                wire:loading.attr="disabled" wire:target="submit,attachments,newAttachments">
                <span wire:loading.remove wire:target="submit">Отправить</span>
                <span wire:loading wire:target="submit">Отправляем…</span>
            </button>
        </x-mobile.page-action-bar>

    </form>


    <x-mobile.request-success-return :message="$successMessage" clear-draft-event="schedule-question-clear-draft" />

    <x-ui.guide
        guide-key="schedule-question-guide-v1"
        :steps="[
            ['title' => 'Вопрос по графику', 'text' => 'Выберите тему, опишите ситуацию и приложите материалы, если они нужны для ответа.'],
            ['title' => 'Добавьте детали', 'text' => 'Укажите дату, смену и желаемое изменение графика, чтобы обращение можно было быстро проверить.'],
            ['title' => 'Отправьте обращение', 'text' => 'Проверьте текст и нажмите «Отправить». До отправки форма только сохраняет черновик.'],
        ]"
    />
</div>
