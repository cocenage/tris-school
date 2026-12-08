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
        $chunks = [];
        $current = '';
        foreach (explode("\n", $text) as $line) {
            if ($current !== '' && mb_strlen($current."\n".$line) > $limit) {
                $chunks[] = $current;
                $current = '';
            }
            while (mb_strlen($line) > $limit) {
                $chunks[] = mb_substr($line, 0, $limit);
                $line = mb_substr($line, $limit);
            }
            $current = $current === '' ? $line : $current."\n".$line;
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    public function send(string $kind, string $source, int $id, string $title, string $text): void
    {
        $chat = (string) config('services.telegram.'.$kind.'_chat_id');
        $thread = (string) config('services.telegram.'.$kind.'_thread_id');
        if (! filled(config('services.telegram.bot_token')) || ! preg_match('/\A-100[0-9]+\z/D', $chat)
            || ! ctype_digit($thread) || (int) $thread < 1
            || ! Schema::hasTable('telegram_outbound_operations')) {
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

            $heading = $title.(count($chunks) > 1 ? ' · '.($index + 1).'/'.count($chunks) : '');
            $lines = explode("\n", $chunk, 2);
            $body = $index === 0
                ? '<b>'.e($lines[0]).'</b>'.(isset($lines[1]) ? "\n".e($lines[1]) : '')
                : e($chunk);
            $receipt = $monitor->withContext($context, fn () => app(TelegramBotService::class)
                ->sendMessage($chat, '<b>'.e($heading).'</b>'."\n".$body, $thread));
            if (! $receipt) {
                Log::warning('Daily form Telegram delivery unconfirmed.', ['kind' => $kind, 'source_id' => $id, 'part' => $index]);
                break;
            }
        }
    }
}
