<?php

namespace App\Services\Telegram;

use App\Models\TelegramOutboundOperation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class DailyFormTelegram
{
    public static function person(string $name, ?string $username): string
    {
        $username = ltrim(trim((string) $username), '@');

        return preg_match('/\A[A-Za-z][A-Za-z0-9_]{3,31}\z/D', $username)
            ? '@'.$username : $name;
    }

    /** Keep every character, even for long evening reports. Escape user text only after splitting. */
    public static function chunks(string $text, int $limit = 3500): array
    {
        if ($limit < 2) {
            throw new \InvalidArgumentException('Chunk limit is too small.');
        }
        $chunks = [];
        $length = static fn (string $value): int => strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2;
        while ($length($text) > $limit) {
            $count = min($limit, mb_strlen($text));
            while ($length(mb_substr($text, 0, $count)) > $limit) {
                $count--;
            }
            $prefix = mb_substr($text, 0, $count);
            $lastBreak = mb_strrpos($prefix, "\n");
            if ($lastBreak !== false && $lastBreak > $count / 2) {
                $count = $lastBreak + 1;
            }
            $chunks[] = mb_substr($text, 0, $count);
            $text = mb_substr($text, $count);
        }
        if ($text !== '') {
            $chunks[] = $text;
        }

        return $chunks;
    }

    public static function configured(string $kind): bool
    {
        $chat = (string) config('services.telegram.'.$kind.'_chat_id');
        $thread = (string) config('services.telegram.'.$kind.'_thread_id');

        return filled(config('services.telegram.bot_token')) && preg_match('/\A-100[0-9]+\z/D', $chat)
            && ctype_digit($thread) && (int) $thread > 0;
    }

    public static function messageBody(string $chunk, int $index = 0): string
    {
        if ($index !== 0) {
            return e($chunk);
        }
        $lines = explode("\n", $chunk, 2);

        return '<b>'.e($lines[0]).'</b>'.(isset($lines[1]) ? "\n".e($lines[1]) : '');
    }

    /**
     * Keep the first published Telegram message as the canonical message for this form.
     * Subsequent saves edit its existing message IDs instead of creating duplicate posts.
     */
    public function send(string $kind, string $source, int $id, string $text): void
    {
        $chat = (string) config('services.telegram.'.$kind.'_chat_id');
        $thread = (string) config('services.telegram.'.$kind.'_thread_id');
        if (! self::configured($kind) || ! Schema::hasTable('telegram_outbound_operations')) {
            Log::warning('Daily form Telegram destination or transport unavailable.', ['kind' => $kind, 'source_id' => $id]);
            return;
        }

        $monitor = app(TelegramOutboundMonitor::class);
        $bot = app(TelegramBotService::class);
        $chunks = self::chunks($text);
        $fingerprint = substr(hash('sha256', $chat.'|'.$thread.'|'.$text), 0, 32);
        // Telegram message IDs are unique only within a chat. Never reuse receipts
        // from another destination, even when the form's source ID is unchanged.
        $journal = static fn () => TelegramOutboundOperation::query()
            ->where('notification_type', $kind)
            ->where('source_type', $source)
            ->where('source_id', (string) $id)
            ->where('bot', 'work')
            ->where('chat_id', $chat)
            ->where('message_thread_id', $thread);

        $previous = $journal()
            ->where('method', 'sendMessage')
            ->whereIn('status', ['sent', 'edited'])
            ->whereNotNull('telegram_message_id')
            ->orderByDesc('id')
            ->get(['id', 'operation_key', 'telegram_message_id']);

        $retainedMessageIds = [];

        foreach ($chunks as $index => $chunk) {
            $sendKey = $kind.':'.$id.':'.$fingerprint.':'.$index;
            $previousMessage = $previous->first(
                fn (TelegramOutboundOperation $operation): bool => str_ends_with((string) $operation->operation_key, ':'.$index)
            );

            $latestEdit = null;
            if ($previousMessage?->telegram_message_id) {
                $retainedMessageIds[] = (int) $previousMessage->telegram_message_id;
                $latestEdit = $journal()
                    ->where('method', 'editMessageText')
                    ->where(function ($query) use ($kind, $id, $index, $previousMessage): void {
                        $prefix = $kind.':'.$id.':%:'.$index.':edit:';
                        $query->where('operation_key', 'like', $prefix.$previousMessage->id.':%')
                            // Older builds omitted the original row ID in edit keys.
                            ->orWhere(function ($legacy) use ($prefix, $previousMessage): void {
                                $legacy->where('operation_key', 'like', $prefix.':%')
                                    ->where('id', '>', $previousMessage->id)
                                    ->where(fn ($receipt) => $receipt
                                        ->where('telegram_message_id', $previousMessage->telegram_message_id)
                                        ->orWhereNull('telegram_message_id'));
                            });
                    })
                    ->whereIn('status', ['edited', 'failed', 'pending', 'uncertain'])
                    ->orderByDesc('id')
                    ->first();

                if ($latestEdit && in_array($latestEdit->status, ['pending', 'uncertain'], true)) {
                    Log::warning('Daily form Telegram edit has an unresolved prior attempt.', [
                        'kind' => $kind, 'source_id' => $id, 'part' => $index, 'status' => $latestEdit->status,
                    ]);
                    return;
                }

                $latestEditFingerprint = $latestEdit
                    ? (explode(':', (string) $latestEdit->operation_key)[2] ?? null)
                    : null;
                $originalFingerprint = explode(':', (string) $previousMessage->operation_key)[2] ?? null;
                if (($latestEdit && $latestEdit->status === 'edited' && $latestEditFingerprint === $fingerprint)
                    || (! $latestEdit && $originalFingerprint === $fingerprint)) {
                    continue;
                }
            }

            $body = self::messageBody($chunk, $index);
            if ($previousMessage?->telegram_message_id) {
                $editKey = $sendKey.':edit:'.$previousMessage->id.':'.($latestEdit?->id ?? 0);
                $context = [
                    'operation_key' => $editKey,
                    'notification_type' => $kind,
                    'method' => 'editMessageText',
                    'bot' => 'work',
                    'source_type' => $source,
                    'source_id' => $id,
                    'chat_id' => $chat,
                    'message_thread_id' => $thread,
                ];

                if (! $monitor->reserveExpected($context)) {
                    continue;
                }

                $edited = $monitor->withContext($context, fn () => $bot->editMessage(
                    $chat,
                    (int) $previousMessage->telegram_message_id,
                    [],
                    $body,
                    forceLegacy: true,
                ));

                if (! $edited) {
                    Log::warning('Daily form Telegram edit was not confirmed.', [
                        'kind' => $kind, 'source_id' => $id, 'part' => $index,
                    ]);
                    return;
                }

                continue;
            }

            $latestSend = $journal()
                ->where('method', 'sendMessage')
                ->orderByDesc('id')
                ->get()
                ->first(fn (TelegramOutboundOperation $operation): bool => str_ends_with((string) $operation->operation_key, ':'.$index));

            if ($latestSend && in_array($latestSend->status, ['pending', 'uncertain'], true)) {
                Log::warning('Daily form Telegram previous delivery is unresolved; duplicate send prevented.', [
                    'kind' => $kind, 'source_id' => $id, 'part' => $index, 'status' => $latestSend->status,
                ]);
                return;
            }

            if ($latestSend && $latestSend->status === 'sent') {
                Log::warning('Daily form Telegram delivery has no message receipt; duplicate send prevented.', [
                    'kind' => $kind, 'source_id' => $id, 'part' => $index,
                ]);
                return;
            }

            if ($latestSend) {
                $sendKey .= ':resend:'.$latestSend->id.':'.$index;
            }

            $context = [
                'operation_key' => $sendKey,
                'notification_type' => $kind,
                'method' => 'sendMessage',
                'bot' => 'work',
                'source_type' => $source,
                'source_id' => $id,
                'chat_id' => $chat,
                'message_thread_id' => $thread,
            ];

            if (! $monitor->reserveExpected($context)) {
                continue;
            }

            $receipt = $monitor->withContext($context, fn () => $bot->sendMessage($chat, $body, $thread));
            if (! $receipt) {
                Log::warning('Daily form Telegram delivery unconfirmed.', [
                    'kind' => $kind, 'source_id' => $id, 'part' => $index,
                ]);
                return;
            }
        }

        // Remove obsolete continuation messages if an edited report became shorter.
        foreach ($previous as $operation) {
            $key = (string) $operation->operation_key;
            $index = (int) substr($key, strrpos($key, ':') + 1);
            if (in_array((int) $operation->telegram_message_id, $retainedMessageIds, true)) {
                continue;
            }

            $deleteContext = [
                'operation_key' => $kind.':'.$id.':'.$fingerprint.':delete:'.$index.':'.$operation->id,
                'notification_type' => $kind,
                'method' => 'deleteMessage',
                'bot' => 'work',
                'source_type' => $source,
                'source_id' => $id,
                'chat_id' => $chat,
                'message_thread_id' => $thread,
            ];
            if (! $monitor->reserveExpected($deleteContext)) {
                continue;
            }

            $deleted = $monitor->withContext($deleteContext, fn () => $bot->deleteMessage(
                $chat,
                (int) $operation->telegram_message_id,
            ));
            if (! $deleted) {
                Log::warning('Daily form Telegram obsolete chunk could not be deleted.', [
                    'kind' => $kind, 'source_id' => $id, 'part' => $index,
                ]);
                continue;
            }

            $journal()
                ->where('method', 'sendMessage')
                ->whereKey($operation->id)
                ->update(['status' => 'deleted']);
        }
    }
}
