<?php

use App\Models\RequestWorkflow;
use App\Services\Forms\RequestWorkflowService;
use App\Services\RolePreviewContext;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public int $workflowId;
    public string $body = '';
    public string $decisionComment = '';
    public array $decisionItems = [];

    public function mount(int $workflowId): void
    {
        $this->workflowId = $workflowId;
        $this->flow();
    }

    private function flow(): RequestWorkflow
    {
        $actor = auth()->user();
        abort_unless($actor && !app(RolePreviewContext::class)->isActive(), 403);
        $flow = RequestWorkflow::with(['events.actor', 'employee', 'responsible'])->findOrFail($this->workflowId);
        abort_unless(app(RequestWorkflowService::class)->canView($flow, $actor), 403);
        return $flow;
    }

    public function act(string $action): void
    {
        abort_unless(in_array($action, ['start', 'ask', 'reply'], true), 422);
        app(RequestWorkflowService::class)->act($this->flow(), auth()->user(), $action, $this->body);
        $this->body = '';
        $this->dispatch('tris-notifications-changed');
        $this->dispatch('request-workflow-changed');
    }

    public function resolve(string $status, int $version): void
    {
        $flow = $this->flow();
        $service = app(RequestWorkflowService::class);
        abort_unless($service->isAssignedReviewer($flow->kind, $flow->request_id, auth()->user()), 403);
        $decisionService = match ($flow->kind) {
            'salary' => app(\App\Services\Forms\SalaryQuestionDecisionService::class),
            'schedule' => app(\App\Services\Forms\ScheduleQuestionDecisionService::class),
            'feedback' => app(\App\Services\Forms\FeedbackSuggestionDecisionService::class),
            default => abort(404),
        };
        $this->validate(['decisionComment' => 'required|string|max:1800']);
        $decisionService->decide($service->find($flow->kind, $flow->request_id), auth()->user(),
            $status, $this->decisionComment, $version, 'filament');
        $this->decisionComment = '';
        $this->dispatch('tris-notifications-changed');
        $this->dispatch('request-workflow-changed');
    }

    public function resolveItems(string $fingerprint): void
    {
        $flow = $this->flow();
        $service = app(RequestWorkflowService::class);
        abort_unless($service->isAssignedReviewer($flow->kind, $flow->request_id, auth()->user()), 403);
        abort_unless(in_array($flow->kind, ['day_off', 'vacation', 'inventory'], true), 404);
        $this->validate([
            'decisionItems' => 'required|array',
            'decisionItems.*.reason' => 'nullable|string|max:600',
            'decisionComment' => 'nullable|string|max:1800',
        ]);
        $review = app(\App\Services\Forms\StructuredRequestReview::class);
        $review->decide($flow->kind, $service->find($flow->kind, $flow->request_id), auth()->user(),
            $fingerprint, $this->decisionItems, $this->decisionComment, false);
        $this->reset('decisionItems', 'decisionComment');
        $this->dispatch('tris-notifications-changed');
        $this->dispatch('request-workflow-changed');
    }

    public function with(): array
    {
        $flow = $this->flow();
        $actor = auth()->user();
        $service = app(RequestWorkflowService::class);
        return [
            'flow' => $flow,
            'manage' => $service->canManage($flow, $actor),
            'canStart' => $service->canStart($flow, $actor),
            'isCovering' => $service->canCover($flow, $actor),
            'canReply' => $flow->stage === 'waiting_employee' && (int) $flow->employee_id === (int) $actor->id,
            'canResolve' => $service->isAssignedReviewer($flow->kind, $flow->request_id, $actor),
            'record' => $service->find($flow->kind, $flow->request_id),
        ];
    }
};
?>
<div class="space-y-3" wire:poll.30s.visible>
    @php
        $messages = $flow->events->whereIn('type', ['ask', 'reply']);
        $history = $flow->events->whereNotIn('type', ['ask', 'reply'])->filter(fn ($event) =>
            in_array($event->type, ['submitted', 'start', 'assigned', 'decision', 'reopened', 'overdue'], true));
    @endphp
    @if($flow->responsible || ($flow->stage !== 'closed' && $flow->due_at))
        <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-[13px] leading-5 text-[#707070]">
            @if($flow->responsible)
                <span>Ответственный · <span class="font-medium text-[#333333]">{{ $flow->responsible->name }}</span></span>
            @endif
            @if($flow->stage !== 'closed' && $flow->due_at)
                <span class="{{ $flow->due_at->isPast() ? 'text-[#B84A42]' : '' }}">До {{ $flow->due_at->timezone('Europe/Rome')->format('d.m H:i') }}</span>
            @endif
        </div>
    @endif
    @if($messages->isNotEmpty())
        <div class="space-y-2 rounded-[16px] bg-[#FAFAFA] p-2.5" role="log" aria-label="Переписка по заявке">
            @foreach($messages as $event)
                @php($mine = (int) $event->actor_id === (int) auth()->id())
                <div wire:key="message-{{ $event->id }}" @class(['flex', 'justify-end' => $mine])>
                    <div @class(['max-w-[88%] rounded-[16px] px-3 py-2', 'rounded-br-[5px] bg-[#E8EFFB]' => $mine, 'rounded-bl-[5px] bg-[#F1F1F1]' => !$mine])>
                        <div class="flex flex-wrap gap-x-2 text-[11px] leading-4 text-[#6D7480]">
                            <span class="font-medium">{{ $mine ? 'Вы' : ($event->actor?->name ?? 'Сотрудник') }}</span>
                            <time>{{ $event->created_at->timezone('Europe/Rome')->format('d.m H:i') }}</time>
                        </div>
                        <p class="mt-0.5 whitespace-pre-wrap break-words text-[14px] leading-5 text-[#292929]">{{ $event->body }}</p>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
    @if($canStart)
        <button type="button" wire:click="act('start')" wire:loading.attr="disabled"
            class="rounded-full bg-[#242424] px-4 py-2 text-[13px] font-medium text-white">{{ $isCovering ? 'Подхватить заявку' : 'Взять в работу' }}</button>
    @endif
    @if($flow->stage !== 'closed' && ($canReply || ($manage && $flow->responsible_id && $flow->stage !== 'waiting_employee')))
        <form wire:submit="act('{{ $canReply ? 'reply' : 'ask' }}')" class="space-y-2">
            <label class="sr-only" for="workflow-body-{{ $flow->id }}">Сообщение</label>
            <textarea id="workflow-body-{{ $flow->id }}" wire:model="body" maxlength="4000" required rows="2"
                class="w-full resize-y rounded-[14px] border border-[#E4E4E4] bg-[#FAFAFA] px-3 py-2 text-[14px] focus:border-[#9BAECF] focus:outline-none"
                placeholder="{{ $canReply ? 'Напишите ответ…' : 'Что нужно уточнить?' }}"></textarea>
            <button type="submit" wire:loading.attr="disabled" class="rounded-full bg-[#3469BC] px-4 py-2 text-[13px] font-medium text-white disabled:opacity-60">Отправить</button>
        </form>
    @endif
    @if($canResolve)
        @if(in_array($flow->kind, ['day_off', 'vacation', 'inventory'], true))
            @php($review = app(\App\Services\Forms\StructuredRequestReview::class))
            @if($review->canOpen($flow->kind, $record, auth()->user(), false))
                @php($rows = $review->rows($flow->kind, $record))
                <details class="text-[13px] text-[#555555]">
                    <summary class="cursor-pointer">Принять решение</summary>
                    <form wire:submit="resolveItems('{{ $review->fingerprint($flow->kind, $record, $rows) }}')" class="mt-2 space-y-3">
                        @foreach($review->snapshot($flow->kind, $rows) as $item)
                            @continue($item['status'] !== 'pending')
                            <fieldset class="space-y-1.5 rounded-xl bg-[#F5F5F5] p-2.5" wire:key="decision-{{ $item['id'] }}">
                                <legend class="px-1 font-medium">{{ $item['label'] }}</legend>
                                @if($flow->kind === 'inventory')
                                    <label class="block">Количество из {{ $item['requested'] }}
                                        <input required type="number" min="0" max="{{ $item['requested'] }}" wire:model="decisionItems.{{ $item['id'] }}.qty"
                                            class="block w-full rounded-lg border border-[#DDDDDD] bg-white p-2">
                                    </label>
                                @else
                                    <label class="mr-3"><input type="radio" name="choice-{{ $flow->id }}-{{ $item['id'] }}" required wire:model="decisionItems.{{ $item['id'] }}.choice" value="approved"> Одобрить</label>
                                    <label><input type="radio" name="choice-{{ $flow->id }}-{{ $item['id'] }}" required wire:model="decisionItems.{{ $item['id'] }}.choice" value="rejected"> Отказать</label>
                                @endif
                                <input aria-label="Причина ограничения или отказа" maxlength="600" placeholder="Причина ограничения или отказа"
                                    wire:model="decisionItems.{{ $item['id'] }}.reason" class="block w-full rounded-lg border border-[#DDDDDD] bg-white p-2">
                            </fieldset>
                        @endforeach
                        <textarea aria-label="Комментарий к решению" wire:model="decisionComment" rows="2" maxlength="1800"
                            placeholder="Комментарий к решению" class="w-full rounded-xl border border-[#E4E4E4] p-2"></textarea>
                        @foreach($errors->all() as $error)<p class="text-red-600">{{ $error }}</p>@endforeach
                        <button type="submit" wire:loading.attr="disabled" class="rounded-full bg-[#242424] px-4 py-2 text-white">Сохранить решение</button>
                    </form>
                </details>
            @endif
        @else
            <details class="text-[13px] text-[#555555]">
                <summary class="cursor-pointer">Принять решение</summary>
                <div class="mt-2 space-y-2">
                    <textarea wire:model="decisionComment" rows="2" maxlength="1800" class="w-full rounded-xl border border-[#E4E4E4] p-2" placeholder="Комментарий к решению"></textarea>
                    @error('decisionComment')<p class="text-red-600">{{ $message }}</p>@enderror
                    <div class="flex flex-wrap gap-2">
                        @foreach($flow->kind === 'feedback' ? ['reviewed' => 'Рассмотрено'] : ['approved' => 'Одобрить', 'rejected' => 'Отказать'] as $status => $label)
                            <button type="button" wire:click="resolve('{{ $status }}', {{ (int) $record->decision_version }})" wire:loading.attr="disabled"
                                class="rounded-full border border-[#DDDDDD] px-3 py-2">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
            </details>
        @endif
    @endif
    @if($history->isNotEmpty())
        <details class="text-[12px] text-[#777777]">
            <summary class="cursor-pointer">История заявки</summary>
            <div class="mt-2 space-y-1">
                @foreach($history as $event)
                    @php($label = match($event->type) {
                        'submitted' => 'Заявка поступила', 'start' => 'Принята в работу',
                        'assigned' => 'Назначен ответственный', 'decision' => 'Решение принято',
                        'reopened' => 'Заявка возобновлена', 'overdue' => 'Нарушен срок',
                    })
                    <p wire:key="event-{{ $event->id }}">{{ $label }} · {{ $event->created_at->timezone('Europe/Rome')->format('d.m H:i') }}</p>
                @endforeach
            </div>
        </details>
    @endif
</div>
