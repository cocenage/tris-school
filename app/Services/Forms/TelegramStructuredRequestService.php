<?php

namespace App\Services\Forms;

use App\Models\StructuredRequestDecision;
use App\Models\TelegramOutboundOperation;
use App\Models\User;
use App\Services\MobilePush\RequestNotification;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOutboundMonitor;
use App\Services\Telegram\TelegramRequestNotSent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TelegramStructuredRequestService
{
    public function __construct(
        private readonly StructuredRequestReview $review,
        private readonly TelegramBotService $telegram,
        private readonly TelegramOutboundMonitor $monitor,
    ) {}

    private function itemLines(string $kind, array $items): array
    {
        $lines = [];
        foreach ($items as $item) {
            $mark = match ($item['status']) {
                'approved', 'issued' => '✅', 'rejected', 'cancelled' => '❌',
                'partially_approved', 'partially_issued' => '🟠', default => '⏳',
            };
            $line = $mark.' '.e($item['label']);
            if ($kind === 'inventory') {
                $line .= $item['status'] === 'pending' ? ' — '.$item['requested'] : ' — '.$item['approved'].' из '.$item['requested'];
            }
            $lines[] = $line;
            if ($item['reason'] !== '') {
                $lines[] = '<i>'.e($item['reason']).'</i>';
            }
        }
        return $lines;
    }

    public function assertLength(string $html, int $limit = 4096): void
    {
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (strlen(mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8')) / 2 > $limit) {
            throw ValidationException::withMessages(['items' => 'Сообщение слишком длинное для Telegram. Сократите комментарии.']);
        }
    }

    public function card(string $kind, Model $record, array $items, ?User $reviewer = null): string
    {
        $record->loadMissing('user');
        $lines = [
            ...TelegramRequestCard::header($this->review->label($kind), $record),
            '<b>'.($kind === 'inventory' ? 'Позиции' : 'Даты').':</b>',
            ...$this->itemLines($kind, $items),
        ];
        $original = trim((string) ($kind === 'inventory' ? $record->comment : $record->reason));
        if ($original !== '') {
            $lines[] = '';
            $lines[] = '💬 <b>Комментарий сотрудника:</b>';
            $lines[] = e(Str::limit($original, 700));
        }
        array_push($lines, ...TelegramRequestCard::decision((string) $record->status));
        if ($reviewer) {
            $lines[] = 'Рассмотрел: '.TelegramRequestCard::employee($reviewer);
            $lines[] = ($record->answered_at ?? $record->reviewed_at ?? $record->processed_at ?? now())->copy()->timezone('Europe/Rome')->format('d.m.Y · H:i');
            if (filled($record->admin_comment)) {
                $lines[] = '';
                $lines[] = $kind === 'inventory'
                    ? StructuredRequestReview::pickupHtml($record->admin_comment)
                    : e($record->admin_comment);
            }
        }

        return TelegramRequestCard::fit(implode("\n", $lines), (string) $record->status, 3900);
    }

    public function result(string $kind, Model $record, array $items): string
    {
        $lines = [
            '<b>TRIS ACADEMY</b>', '<b>'.$this->review->label($kind).'</b>',
            '',
            '<b>'.TelegramRequestCard::status((string) $record->status).'</b>',
            '',
            ...$this->itemLines($kind, $items),
        ];
        if (filled($record->admin_comment)) {
            $lines[] = '';
            $lines[] = $kind === 'inventory'
                ? StructuredRequestReview::pickupHtml($record->admin_comment)
                : e($record->admin_comment);
        }
        return TelegramRequestCard::fit(implode("\n", $lines), (string) $record->status);
    }

    public function keyboard(string $kind, int $id, bool $pending): array
    {
        $buttons = [];
        $bot = trim((string) config('services.telegram.bot_username'), ' @');
        if ($pending && preg_match('/^[a-z][a-z0-9_]{4,31}$/iD', $bot)) {
            $buttons[] = [['text' => 'Рассмотреть заявку', 'url' => 'https://t.me/'.$bot.'?startapp=review_'.$kind.'_'.$id.'&mode=compact']];
            return ['inline_keyboard' => $buttons];
        }
        $buttons[] = [['text' => 'Открыть заявку', 'url' => $this->review->resourceUrl($kind, $id)]];
        return ['inline_keyboard' => $buttons];
    }

    public function sendCreated(string $kind, Model $record): void
    {
        $record->refresh();
        if (filled($record->telegram_source_message_id)) {
            return;
        }
        [$chat, $thread] = $this->review->destination($kind);
        $bot = trim((string) config('services.telegram.bot_username'), ' @');
        if ($chat === '' || ($thread !== '' && ! ctype_digit($thread)) || ! filled(config('services.telegram.bot_token'))
            || ! preg_match('/^[a-z][a-z0-9_]{4,31}$/iD', $bot)) {
            throw new \RuntimeException('Structured review Telegram destination is not configured.');
        }
        $rows = $this->review->rows($kind, $record);
        $decision = (int) $record->telegram_review_version > 0
            ? StructuredRequestDecision::query()->where('kind', $kind)->where('request_id', $record->id)
                ->where('version', $record->telegram_review_version)->firstOrFail()
            : null;
        if ($rows->isEmpty() || (! $decision && ! $rows->contains('status', 'pending'))
            || ($record->telegram_review_version === null && ! $rows->every(fn ($row) => $row->status === 'pending'))) {
            throw new \RuntimeException('Compact review requires a pending request or a saved decision.');
        }
        $text = $decision ? $decision->card_html."\n".TelegramRequestCard::delivery($decision->delivery_status)
            : $this->card($kind, $record, $this->review->snapshot($kind, $rows));
        $this->assertLength($text);
        $key = $kind.':created:'.$record->id;
        $context = [
            'operation_key' => $key, 'notification_type' => 'structured_'.$kind, 'bot' => 'work',
            'source_type' => class_basename($record), 'source_id' => $record->id,
            'chat_id' => $chat, 'message_thread_id' => $thread !== '' ? $thread : null,
        ];
        if (! $this->monitor->reserveExpected($context)) {
            $receipt = TelegramOutboundOperation::query()->where('operation_key', $key)
                ->where('notification_type', 'structured_'.$kind)->where('status', 'sent')
                ->where('chat_id', $chat)->where('message_thread_id', $thread !== '' ? $thread : null)->first();
            if ($receipt?->telegram_message_id) {
                $this->rememberSource($kind, $record, $chat, $thread, $receipt->telegram_message_id);
            }
            return;
        }
        try {
            $id = $this->monitor->withContext($context, fn () => $this->telegram->sendMessage(
                $chat, $text, $thread !== '' ? $thread : null, replyMarkup: $this->keyboard($kind, $record->id, ! $decision),
            ));
        } catch (TelegramRequestNotSent $exception) {
            TelegramOutboundOperation::query()->where('operation_key', $key)->whereIn('status', ['pending', 'uncertain'])->update(['status' => 'expected']);
            throw $exception;
        }
        if (! $id) {
            throw new \RuntimeException('Structured source delivery was not confirmed.');
        }
        $this->rememberSource($kind, $record, $chat, $thread, $id);
    }

    private function rememberSource(string $kind, Model $record, string $chat, string $thread, int $id): void
    {
        $decisionId = \Illuminate\Support\Facades\DB::transaction(function () use ($kind, $record, $chat, $thread, $id) {
            $current = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            if (filled($current->telegram_source_message_id)) {
                return null;
            }
            $current->forceFill([
                'telegram_source_chat_id' => $chat,
                'telegram_source_message_id' => $id,
                'telegram_source_thread_id' => $thread !== '' ? (int) $thread : null,
                'telegram_review_version' => $current->telegram_review_version ?? 0,
            ])->saveQuietly();
            $decision = StructuredRequestDecision::query()->where('kind', $kind)->where('request_id', $current->id)
                ->where('version', $current->telegram_review_version)->first();
            if ($decision) {
                $decision->update([
                    'source_chat_id' => $chat, 'source_message_id' => $id,
                    'card_sync_status' => 'pending', 'card_sync_attempts' => 0,
                ]);
            }
            return $decision?->id;
        }, 3);
        if ($decisionId) {
            try {
                \App\Jobs\DeliverStructuredRequestDecision::dispatch($decisionId)->afterCommit();
            } catch (\Throwable $exception) {
                Log::warning('Late structured card reconciliation could not be queued.', ['request_id' => $record->id]);
            }
        }
    }

    public function deliver(StructuredRequestDecision $decision): void
    {
        $key = 'structured:'.$decision->id.':result';
        if ($decision->delivery_status === 'uncertain') {
            $receipt = TelegramOutboundOperation::query()->where('operation_key', $key)->where('status', 'sent')->first();
            if ($receipt?->telegram_message_id) {
                $this->markDelivered($decision, $receipt->telegram_message_id);
            }
            return;
        }
        if ($decision->delivery_status !== 'pending') {
            return;
        }
        $model = StructuredRequestReview::model($decision->kind);
        $record = $model::query()->find($decision->request_id);
        if (! $record || (int) $record->telegram_review_version !== $decision->version) {
            $decision->update(['delivery_status' => 'failed']);
            return;
        }
        if (app(RequestNotification::class)->deliver((int) $record->user_id, $decision->kind, (int) $record->id, $decision->status, $key)) {
            $decision->update(['delivery_status' => 'push_accepted']);
            return;
        }
        if (! $decision->recipient_chat_id || ! filled(config('services.telegram.bot_token'))) {
            $decision->update(['delivery_status' => 'failed']);
            return;
        }
        if (StructuredRequestDecision::query()->whereKey($decision->id)->where('delivery_status', 'pending')
            ->update(['delivery_status' => 'uncertain']) !== 1) {
            return;
        }
        $context = [
            'operation_key' => $key, 'notification_type' => 'structured_'.$decision->kind.'_result', 'bot' => 'work',
            'source_type' => class_basename(StructuredRequestReview::model($decision->kind)),
            'source_id' => $decision->request_id, 'chat_id' => $decision->recipient_chat_id,
        ];
        $this->monitor->expect($context);
        try {
            $id = $this->monitor->withContext($context, fn () => $this->telegram->sendMessage(
                $decision->recipient_chat_id, $decision->result_html,
                replyMarkup: ['inline_keyboard' => [[['text' => 'Открыть заявку', 'url' => route('page-applications', ['request' => $decision->kind.':'.$decision->request_id])]]]],
            ));
            if ($id) {
                $this->markDelivered($decision, $id);
                return;
            }
            $receipt = TelegramOutboundOperation::query()->where('operation_key', $key)->first();
            if ($receipt?->status === 'failed' && $receipt->error_code >= 400 && $receipt->error_code < 500 && $receipt->error_code !== 408) {
                $decision->update(['delivery_status' => 'failed']);
            }
        } catch (TelegramRequestNotSent $exception) {
            $decision->update(['delivery_status' => 'pending']);
            throw $exception;
        } catch (\Throwable $exception) {
            Log::warning('Structured result delivery uncertain.', ['decision_id' => $decision->id, 'exception' => class_basename($exception)]);
        }
    }

    private function markDelivered(StructuredRequestDecision $decision, int $id): void
    {
        $decision->update(['delivery_status' => 'sent', 'telegram_message_id' => $id]);
        $model = StructuredRequestReview::model($decision->kind);
        $model::query()->whereKey($decision->request_id)->where('telegram_review_version', $decision->version)
            ->whereNull('notified_at')->update(['notified_at' => now()]);
    }

    public function syncSource(StructuredRequestDecision $decision): bool
    {
        $decision->refresh();
        [$chat, $thread] = $this->review->destination($decision->kind);
        $model = StructuredRequestReview::model($decision->kind);
        $record = $model::query()->find($decision->request_id);
        if ($record && (int) $record->telegram_review_version !== $decision->version) {
            $decision->update(['card_sync_status' => 'superseded']);
            return false;
        }
        if ($record && ! $record->telegram_source_message_id) {
            // The decision is durable; the late card will bind and reconcile itself.
            $decision->update(['card_sync_status' => 'superseded']);
            return false;
        }
        if (! $record || ! $this->review->hasSource($decision->kind, $record)
            || $decision->source_chat_id !== $chat || (int) $record->telegram_source_message_id !== $decision->source_message_id) {
            $decision->update(['card_sync_status' => 'failed', 'card_sync_attempts' => 5]);
            return false;
        }
        $context = [
            'operation_key' => 'structured:'.$decision->id.':edit:'.$decision->delivery_status,
            'notification_type' => 'structured_'.$decision->kind, 'method' => 'editMessageText', 'bot' => 'work',
            'source_type' => class_basename($record), 'source_id' => $record->id,
            'chat_id' => $chat, 'message_thread_id' => $thread !== '' ? $thread : null,
        ];
        $delivery = TelegramRequestCard::delivery($decision->delivery_status);
        $this->monitor->expect($context);
        try {
            $edited = $this->monitor->withContext($context, fn () => $this->telegram->editMessage(
                $chat, $decision->source_message_id, [], $decision->card_html."\n".$delivery,
                $this->keyboard($decision->kind, $record->id, false), forceLegacy: true,
            ));
        } catch (\Throwable $exception) {
            $edited = false;
            Log::warning('Structured card sync failed.', ['decision_id' => $decision->id, 'exception' => class_basename($exception)]);
        }
        $decision->update(['card_sync_status' => $edited ? 'synced' : 'failed', 'card_sync_attempts' => min(5, $decision->card_sync_attempts + 1)]);
        return $edited;
    }
}
