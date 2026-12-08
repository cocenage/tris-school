<?php

namespace App\Services\Telegram;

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

    public function send(string $kind, string $source, int $id, string $text): void
    {
        $chat = (string) config('services.telegram.'.$kind.'_chat_id');
        $thread = (string) config('services.telegram.'.$kind.'_thread_id');
        if (! self::configured($kind) || ! Schema::hasTable('telegram_outbound_operations')) {
            Log::warning('Daily form Telegram destination or transport unavailable.', ['kind' => $kind, 'source_id' => $id]);
            return;
        }

        $monitor = app(TelegramOutboundMonitor::class);
        $chunks = self::chunks($text);
        $fingerprint = substr(hash('sha256', $chat.'|'.$thread.'|'.$text), 0, 32);
        foreach ($chunks as $index => $chunk) {
            $context = [
                'operation_key' => $kind.':'.$id.':'.$fingerprint.':'.$index,
                'notification_type' => $kind,
                'method' => 'sendMessage', 'bot' => 'work',
                'source_type' => $source, 'source_id' => $id,
                'chat_id' => $chat, 'message_thread_id' => $thread,
            ];
            if (! $monitor->reserveExpected($context)) {
                continue;
            }

            $body = self::messageBody($chunk, $index);
            $receipt = $monitor->withContext($context, fn () => app(TelegramBotService::class)
                ->sendMessage($chat, $body, $thread));
            if (! $receipt) {
                Log::warning('Daily form Telegram delivery unconfirmed.', ['kind' => $kind, 'source_id' => $id, 'part' => $index]);
                break;
            }
        }
    }
}
