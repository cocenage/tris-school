<?php

namespace App\Services\Telegram;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramBotService
{
    public function answerInlineQuery(string $queryId, array $results): bool
    {
        $token = config('services.telegram.bot_token');
        if (! filled($token)) {
            return false;
        }

        $response = $this->postTelegramApi($token, 'answerInlineQuery', [
            'inline_query_id' => $queryId,
            'results' => $results,
            'cache_time' => 0,
            'is_personal' => true,
        ], 5, 3);

        return $response->successful() && data_get($response->json(), 'ok') === true;
    }

    public function sendMessage(
        string $chatId,
        string $text,
        ?string $threadId = null,
        ?string $replyToMessageId = null,
        ?array $replyMarkup = null,
    ): ?int {
        return $this->sendMessageUsingToken(
            config('services.telegram.bot_token'),
            $chatId,
            $text,
            $threadId,
            $replyToMessageId,
            $replyMarkup,
        );
    }

    public function sendPhoto(string $chatId, string $path, string $caption, ?string $threadId = null): ?int
    {
        $token = config('services.telegram.bot_token');

        if (! filled($token)) {
            Log::warning('Telegram bot token is not configured.');

            return null;
        }

        if (! is_file($path) || ! is_readable($path)) {
            Log::warning('Telegram photo attachment is not readable.');

            return null;
        }

        $photo = @fopen($path, 'rb');
        if (! is_resource($photo)) {
            Log::warning('Telegram photo attachment could not be opened.');

            return null;
        }

        try {
            $request = $this->telegramApiRequest(10, 3)
                ->attach('photo', $photo, basename($path));
            $payload = [
                'chat_id' => $chatId,
                'caption' => $caption,
                'parse_mode' => 'HTML',
            ];

            if (filled($threadId)) {
                $payload['message_thread_id'] = (int) $threadId;
            }

            $response = $request->post("https://api.telegram.org/bot{$token}/sendPhoto", $payload);
        } catch (ConnectionException) {
            throw new ConnectionException('Telegram API connection failed for sendPhoto.');
        } finally {
            fclose($photo);
        }

        $telegramResult = $response->json();
        $messageId = data_get($telegramResult, 'result.message_id');
        $apiOk = data_get($telegramResult, 'ok');
        $apiErrorCode = data_get($telegramResult, 'error_code');

        Log::info('Telegram sendPhoto response', [
            'status' => $response->status(),
            'successful' => $response->successful(),
            'api_ok' => is_bool($apiOk) ? $apiOk : null,
            'api_error_code' => is_numeric($apiErrorCode) ? (int) $apiErrorCode : null,
            'receipt_present' => is_numeric($messageId),
        ]);

        return $response->successful() && $apiOk === true && is_numeric($messageId)
            ? (int) $messageId
            : null;
    }

    public function sendAnalyticsMessage(string $chatId, string $text, string $threadId): ?int
    {
        return $this->sendMessageUsingToken(
            config('services.telegram.analytics_bot_token'),
            $chatId,
            $text,
            $threadId,
        );
    }

    public function editAnalyticsMessage(string $chatId, string $messageId, string $text): bool
    {
        $token = config('services.telegram.analytics_bot_token');

        return filled($token) && $this->editHtmlMessage($token, $chatId, $messageId, $text);
    }

    public function deleteMessage(string $chatId, int|string $messageId): bool
    {
        $token = config('services.telegram.bot_token');
        if (! filled($token)) {
            return false;
        }

        $response = $this->postTelegramApi($token, 'deleteMessage', [
            'chat_id' => $chatId,
            'message_id' => (int) $messageId,
        ], 10, 3);

        return $response->successful() && data_get($response->json(), 'ok') === true;
    }

    public function sendScheduledMessage(string $chatId, string $text, ?string $threadId = null, ?array $replyMarkup = null): ?int
    {
        $token = config('services.telegram.scheduled_bot_token');

        if (! filled($token)) {
            Log::warning('Scheduled Telegram bot token is not configured.');

            return null;
        }

        return $this->sendMessageUsingToken($token, $chatId, $text, $threadId, replyMarkup: $replyMarkup, throwOnHttpFailure: true);
    }

    public function sendWorkControlMessage(string $chatId, string $text, ?string $threadId = null, ?array $replyMarkup = null, ?string $replyToMessageId = null): ?int
    {
        return $this->sendMessageUsingToken(
            config('services.telegram.bot_token'), $chatId, $text, $threadId,
            replyToMessageId: $replyToMessageId, replyMarkup: $replyMarkup, throwOnHttpFailure: true,
        );
    }

    public function answerScheduledCallback(string $callbackQueryId, string $text): bool
    {
        $token = config('services.telegram.scheduled_bot_token');
        if (! filled($token)) {
            return false;
        }

        try {
            return $this->postTelegramApi($token, 'answerCallbackQuery', [
                'callback_query_id' => $callbackQueryId,
                'text' => $text,
            ], 3, 1)->successful();
        } catch (\Throwable $exception) {
            Log::warning('Scheduled Telegram callback answer failed.', ['exception' => class_basename($exception)]);

            return false;
        }
    }

    public function clearScheduledMessageButtons(string $chatId, int|string $messageId): bool
    {
        $token = config('services.telegram.scheduled_bot_token');
        if (! filled($token)) {
            return false;
        }

        try {
            return $this->postTelegramApi($token, 'editMessageReplyMarkup', [
                'chat_id' => $chatId,
                'message_id' => (int) $messageId,
                'reply_markup' => ['inline_keyboard' => []],
            ], 3, 1)->successful();
        } catch (\Throwable $exception) {
            Log::warning('Scheduled Telegram control buttons could not be cleared.', ['exception' => class_basename($exception)]);

            return false;
        }
    }

    private function sendMessageUsingToken(
        ?string $token,
        string $chatId,
        string $text,
        ?string $threadId = null,
        ?string $replyToMessageId = null,
        ?array $replyMarkup = null,
        bool $throwOnHttpFailure = false,
    ): ?int {
        if (! $token) {
            Log::warning('Telegram bot token is not configured.');

            return null;
        }

        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];

        if ($threadId) {
            $payload['message_thread_id'] = (int) $threadId;
        }

        if ($replyToMessageId) {
            $payload['reply_to_message_id'] = (int) $replyToMessageId;
            $payload['allow_sending_without_reply'] = true;
        }

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = $this->postTelegramApi($token, 'sendMessage', $payload, 5, 3);

        // Never log the outbound payload or Telegram response body: they may
        // contain chat identifiers, message text, callback data, or sensitive
        // API details. Keep only status and numeric response metadata.
        $telegramResult = $response->json();
        $messageId = data_get($telegramResult, 'result.message_id');
        $apiOk = data_get($telegramResult, 'ok');
        $apiErrorCode = data_get($telegramResult, 'error_code');

        Log::info('Telegram sendMessage response', [
            'status' => $response->status(),
            'successful' => $response->successful(),
            'api_ok' => is_bool($apiOk) ? $apiOk : null,
            'api_error_code' => is_numeric($apiErrorCode) ? (int) $apiErrorCode : null,
            'receipt_present' => is_numeric($messageId),
        ]);

        if ($throwOnHttpFailure) {
            $response->throw();
        }

        return $response->successful() && $apiOk === true && is_numeric($messageId)
            ? (int) $messageId
            : null;
    }

    /**
     * Send a structured Rich Message and transparently fall back to the
     * existing HTML message when the Bot API or the current chat rejects it.
     */
    public function sendRichMessage(
        string $chatId,
        array $richMessage,
        string $fallbackHtml,
        ?string $threadId = null,
        ?string $replyToMessageId = null,
        ?array $replyMarkup = null,
        bool $preferRich = false,
        bool $buttonsInRichBody = false,
    ): ?int {
        return $this->sendRichMessageUsingToken(
            config('services.telegram.bot_token'), $chatId, $richMessage, $fallbackHtml, $threadId, $replyToMessageId, $replyMarkup,
            preferRich: $preferRich, buttonsInRichBody: $buttonsInRichBody,
        );
    }

    public function sendAnalyticsRichMessage(
        string $chatId,
        array $richMessage,
        string $fallbackHtml,
        ?string $threadId = null,
        ?string $replyToMessageId = null,
        ?array $replyMarkup = null,
        ?int $maxFallbackVisibleLength = null,
    ): ?int {
        return $this->sendRichMessageUsingToken(
            config('services.telegram.analytics_bot_token'), $chatId, $richMessage, $fallbackHtml, $threadId, $replyToMessageId, $replyMarkup, $maxFallbackVisibleLength,
        );
    }

    private function sendRichMessageUsingToken(
        ?string $token,
        string $chatId,
        array $richMessage,
        string $fallbackHtml,
        ?string $threadId,
        ?string $replyToMessageId,
        ?array $replyMarkup,
        ?int $maxFallbackVisibleLength = null,
        bool $preferRich = false,
        bool $buttonsInRichBody = false,
    ): ?int {

        if (! $token) {
            Log::warning('Telegram bot token is not configured.');

            return null;
        }

        if (! $preferRich && ! config('services.telegram.rich_messages_enabled', false)) {
            if (! $this->fallbackWithinLimit($fallbackHtml, $maxFallbackVisibleLength)) {
                return null;
            }

            return $this->sendMessageUsingToken(
                $token,
                chatId: $chatId,
                text: $fallbackHtml,
                threadId: $threadId,
                replyToMessageId: $replyToMessageId,
                replyMarkup: $replyMarkup,
            );
        }

        $payload = [
            'chat_id' => $chatId,
            'rich_message' => $richMessage,
            'disable_web_page_preview' => true,
        ];

        $this->addMessageOptions($payload, $threadId, $replyToMessageId, $buttonsInRichBody ? null : $replyMarkup);

        try {
            $response = $this->postTelegramApi($token, 'sendRichMessage', $payload, 10, 3);

            $messageId = data_get($response->json(), 'result.message_id');
            if ($response->successful() && data_get($response->json(), 'ok', true) && is_numeric($messageId)) {
                return (int) $messageId;
            }

            if (! $response->clientError() || data_get($response->json(), 'ok') !== false) {
                Log::warning('Telegram Rich Message outcome is uncertain; fallback was not sent.', [
                    'status' => $response->status(),
                ]);

                return null;
            }

            Log::warning('Telegram Rich Message was explicitly rejected; using HTML fallback.', ['status' => $response->status()]);
        } catch (\Throwable $e) {
            if ($buttonsInRichBody && $e instanceof ConnectionException) {
                throw $e;
            }
            Log::warning('Telegram Rich Message outcome is uncertain; fallback was not sent.', [
                'exception' => class_basename($e),
            ]);

            return null;
        }

        if (! $this->fallbackWithinLimit($fallbackHtml, $maxFallbackVisibleLength)) {
            return null;
        }

        return $this->sendMessageUsingToken($token, $chatId, $fallbackHtml, $threadId, $replyToMessageId, $replyMarkup);
    }

    private function fallbackWithinLimit(string $fallbackHtml, ?int $maxFallbackVisibleLength): bool
    {
        if ($maxFallbackVisibleLength === null) {
            return true;
        }

        $visibleLength = TelegramRichMessageBuilder::htmlVisibleLength($fallbackHtml);
        if ($visibleLength <= $maxFallbackVisibleLength) {
            return true;
        }

        Log::warning('Telegram HTML fallback exceeds its safe message length; not sent.', [
            'visible_length' => $visibleLength,
            'safe_limit' => $maxFallbackVisibleLength,
        ]);

        return false;
    }

    /**
     * Edit an existing message as Rich Message, falling back to HTML text.
     */
    public function editMessage(
        string $chatId,
        int|string $messageId,
        array $richMessage,
        string $fallbackHtml,
        ?array $replyMarkup = null,
        bool $forceLegacy = false,
        bool $preferRich = false,
        bool $buttonsInRichBody = false,
    ): bool {
        $token = config('services.telegram.bot_token');

        if (! $token) {
            return false;
        }

        if ($forceLegacy || (! $preferRich && ! config('services.telegram.rich_messages_enabled', false))) {
            return $this->editHtmlMessage(
                token: $token,
                chatId: $chatId,
                messageId: $messageId,
                html: $fallbackHtml,
                replyMarkup: $replyMarkup,
            );
        }

        $richPayload = [
            'chat_id' => $chatId,
            'message_id' => (int) $messageId,
            'rich_message' => $richMessage,
        ];

        if ($buttonsInRichBody) {
            $richPayload['reply_markup'] = ['inline_keyboard' => []];
        } elseif ($replyMarkup !== null) {
            $richPayload['reply_markup'] = $replyMarkup;
        }

        try {
            $response = $this->postTelegramApi($token, 'editMessageText', $richPayload, 10, 3);

            if (($response->successful() && data_get($response->json(), 'ok', true))
                || ($buttonsInRichBody && $this->messageNotModified($response))) {
                return true;
            }
            if ($buttonsInRichBody && ! in_array($response->status(), [400, 404], true)) {
                return false;
            }
        } catch (\Throwable $e) {
            Log::warning($buttonsInRichBody ? 'Telegram Rich Message edit could not be confirmed.' : 'Telegram Rich Message edit failed; using HTML fallback.', [
                'exception' => class_basename($e),
            ]);
            if ($buttonsInRichBody) {
                return false;
            }
        }

        $fallbackPayload = [
            'chat_id' => $chatId,
            'message_id' => (int) $messageId,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'text' => $fallbackHtml,
        ];

        if ($replyMarkup !== null) {
            $fallbackPayload['reply_markup'] = $replyMarkup;
        }

        $fallbackResponse = $this->postTelegramApi($token, 'editMessageText', $fallbackPayload, 10, 3);

        return ($fallbackResponse->successful() && data_get($fallbackResponse->json(), 'ok', true))
            || ($buttonsInRichBody && $this->messageNotModified($fallbackResponse));
    }

    private function editHtmlMessage(
        string $token,
        string $chatId,
        int|string $messageId,
        string $html,
        ?array $replyMarkup = null,
    ): bool {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => (int) $messageId,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'text' => $html,
        ];

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }

        $response = $this->postTelegramApi($token, 'editMessageText', $payload, 10, 3);

        return ($response->successful() && data_get($response->json(), 'ok', true)) || $this->messageNotModified($response);
    }

    private function messageNotModified(Response $response): bool
    {
        return $response->status() === 400
            && str_contains(mb_strtolower((string) data_get($response->json(), 'description')), 'message is not modified');
    }

    private function postTelegramApi(
        string $token,
        string $method,
        array $payload,
        int $timeout,
        int $connectTimeout,
    ): Response {
        try {
            return $this->telegramApiRequest($timeout, $connectTimeout)
                ->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
        } catch (ConnectionException $exception) {
            // Telegram's Bot API embeds the bot token in the request path.
            // Do not let Guzzle's original URL-bearing exception escape.
            $cause = $exception->getPrevious();
            $context = $cause instanceof ConnectException ? $cause->getHandlerContext() : [];
            $errno = $context['errno'] ?? null;
            // cURL 5/6/7 mean name resolution or connection establishment failed.
            // cURL 28 also covers response timeouts, so only retry a timeout when
            // the transport explicitly reports connection failure and zero request bytes.
            $notSent = in_array($errno, [5, 6, 7], true)
                || ($errno === 28 && $this->isBeforeConnectTimeout($context));
            Log::warning('Telegram API connection failed.', [
                'method' => $method,
                'connection_error_code' => is_int($errno) ? $errno : null,
                'request_not_sent' => $notSent,
            ]);
            if ($notSent) {
                throw new TelegramRequestNotSent("Telegram API did not connect for {$method}.", $errno);
            }
            throw new ConnectionException("Telegram API connection failed for {$method}.");
        }
    }

    private function isBeforeConnectTimeout(array $context): bool
    {
        if (! preg_match('/\b(?:connection timed out|connection timeout|failed to connect)\b/i', (string) ($context['error'] ?? ''))) {
            return false;
        }

        // Missing or nonzero statistics leave the result ambiguous. In particular,
        // never resend a POST which may have reached Telegram before a read timeout.
        foreach (['connect_time', 'pretransfer_time', 'request_size', 'size_upload', 'http_code'] as $key) {
            if (! isset($context[$key]) || ! is_numeric($context[$key]) || (float) $context[$key] !== 0.0) {
                return false;
            }
        }

        return true;
    }

    private function telegramApiRequest(int $timeout, int $connectTimeout): PendingRequest
    {
        return Http::withOptions([
            'force_ip_resolve' => config('services.telegram.ip_resolve', 'v6'),
        ])
            ->timeout($timeout)
            ->connectTimeout($connectTimeout);
    }

    private function addMessageOptions(
        array &$payload,
        ?string $threadId,
        ?string $replyToMessageId,
        ?array $replyMarkup,
    ): void {
        if ($threadId) {
            $payload['message_thread_id'] = (int) $threadId;
        }

        if ($replyToMessageId) {
            $payload['reply_parameters'] = [
                'message_id' => (int) $replyToMessageId,
                'allow_sending_without_reply' => true,
            ];
        }

        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
    }
}
