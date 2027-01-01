<?php

namespace App\Jobs;

use App\Services\MobilePush\RequestNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class NotifyRequestWorkflow implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $userId, public string $kind, public int $requestId, public string $type, public string $key) {}

    public function handle(RequestNotification $notification): void
    {
        $flow = \App\Models\RequestWorkflow::where('kind', $this->kind)->where('request_id', $this->requestId)->first();
        if (!$flow || $flow->nextActorId() !== $this->userId) return;
        if ($notification->deliver($this->userId, $this->kind, $this->requestId, $this->type, $this->key)) return;
        $user = \App\Models\User::query()->activeStaff()->find($this->userId);
        if (!$user || !$user->telegram_id || !config('services.telegram.bot_token')) return;
        $text = RequestNotification::payload($this->kind, $this->requestId, $this->type)['title'];
        app(\App\Services\Telegram\TelegramBotService::class)->sendMessage((string) $user->telegram_id, $text, replyMarkup: [
            'inline_keyboard' => [[['text' => 'Открыть заявку', 'url' => route('page-applications.workflows', $flow->id)]]],
        ]);
    }
}
