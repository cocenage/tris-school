<?php

namespace App\Services\Telegram;

use App\Models\TelegramOutboundOperation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;
use WeakMap;

/** Observes every outbound Telegram content request, including legacy direct HTTP calls. */
class TelegramOutboundMonitor
{
    private const DIGEST_TYPES = [
        'calendar', 'morning_digest', 'scheduled_control_summary', 'evening_intelligence', 'linen_defect',
    ];

    private WeakMap $inFlight;

    /** Laravel creates a new Request object for connection failures. */
    private array $inFlightByRoute = [];

    private ?array $context = null;

    public function __construct()
    {
        $this->inFlight = new WeakMap;
    }

    /** Reserve a business notification before it reaches the transport. */
    public function expect(array $context): void
    {
        $this->safely(function () use ($context): void {
            if (empty($context['operation_key']) || ! Schema::hasTable('telegram_outbound_operations')) {
                return;
            }

            TelegramOutboundOperation::query()->firstOrCreate(
                ['operation_key' => $context['operation_key']],
                [
                    'notification_type' => $context['notification_type'] ?? 'other',
                    'method' => $context['method'] ?? 'sendMessage',
                    'bot' => $context['bot'] ?? 'work',
                    'chat_id' => $context['chat_id'] ?? null,
                    'message_thread_id' => $context['message_thread_id'] ?? null,
                    'source_type' => $context['source_type'] ?? null,
                    'source_id' => isset($context['source_id']) ? (string) $context['source_id'] : null,
                    'scheduled_for' => $context['scheduled_for'] ?? null,
                    'status' => 'expected',
                ],
            );
        });
    }

    /** Atomically claim an expected operation before its first transport attempt. */
    public function reserveExpected(array $context): bool
    {
        $operationKey = $context['operation_key'] ?? null;

        if (! is_string($operationKey) || trim($operationKey) === '') {
            return false;
        }

        try {
            if (! Schema::hasTable('telegram_outbound_operations')) {
                return false;
            }

            $this->expect($context);

            return TelegramOutboundOperation::query()
                ->where('operation_key', $operationKey)
                ->where('status', 'expected')
                ->when(($context['notification_type'] ?? null) === 'morning_digest', fn ($query) => $query
                    ->where('attempts', 0)->whereNull('attempted_at')->whereNull('telegram_message_id'))
                ->update([
                    'status' => 'pending',
                    'updated_at' => now(),
                ]) === 1;
        } catch (Throwable $exception) {
            Log::warning('Telegram outbound reservation unavailable.', ['error' => class_basename($exception)]);

            return false;
        }
    }

    /** @template T */
    public function withContext(array $context, callable $send): mixed
    {
        $previous = $this->context;
        $this->context = $context;

        try {
            return $send();
        } finally {
            $this->context = $previous;
        }
    }

    public function sending(RequestSending $event): void
    {
        $this->safely(function () use ($event): void {
            $method = $this->telegramMethod($event->request);
            if ($method === null || ! Schema::hasTable('telegram_outbound_operations')) {
                return;
            }

            $data = $event->request->data();
            $context = $this->context ?? [];
            $source = $this->sourceReference();
            $key = $context['operation_key'] ?? null;
            $chatId = isset($data['chat_id']) ? (string) $data['chat_id'] : ($context['chat_id'] ?? null);
            $threadId = isset($data['message_thread_id'])
                ? (string) $data['message_thread_id']
                : ($context['message_thread_id'] ?? null);
            $attributes = [
                'notification_type' => $context['notification_type'] ?? $this->notificationType(),
                'method' => $method,
                'bot' => $this->bot($event->request),
                'chat_id' => $chatId,
                'message_thread_id' => $threadId,
                'district' => $context['district'] ?? $this->districtForChat($chatId),
                'source_type' => $context['source_type'] ?? $source['type'] ?? null,
                'source_id' => isset($context['source_id']) ? (string) $context['source_id'] : ($source['id'] ?? null),
                'scheduled_for' => $context['scheduled_for'] ?? null,
            ];

            $operation = $key !== null
                ? TelegramOutboundOperation::query()->firstOrCreate(['operation_key' => $key], $attributes)
                : TelegramOutboundOperation::query()->create($attributes);

            $operation->fill($attributes);
            $operation->attempts++;
            $operation->attempted_at = now();
            $operation->status = 'pending';
            $operation->error_code = null;
            $operation->error_reason = null;
            $operation->save();

            $this->recordDigestEvent($operation, 'send_attempt', 'attempted', ['attempt' => $operation->attempts]);

            $this->inFlight[$event->request] = $operation->getKey();
            $this->inFlightByRoute[$this->routeFingerprint($event->request)] = $operation->getKey();
        });
    }

    public function received(ResponseReceived $event): void
    {
        $this->safely(function () use ($event): void {
            $operation = $this->operation($event->request);
            if ($operation === null) {
                return;
            }

            $result = $event->response->json();
            $context = $this->context ?? [];
            $isEdit = str_starts_with($operation->method, 'editMessage');
            $isDelete = $operation->method === 'deleteMessage';
            $notModified = ($context['accept_not_modified_edit'] ?? false)
                && $isEdit
                && $event->response->status() === 400
                && str_contains(mb_strtolower((string) data_get($result, 'description')), 'message is not modified');
            $accepted = ($event->response->successful() && data_get($result, 'ok') === true) || $notModified;
            $messageId = data_get($result, 'result.message_id') ?: data_get($result, 'result.0.message_id');
            $hasReceipt = $isEdit || $isDelete || is_numeric($messageId);

            if (! $accepted) {
                $description = (string) data_get($result, 'description', '');
                // Telegram may echo URLs or message fragments. Keep only known API diagnostics.
                $safeDescription = match (true) {
                    str_contains(strtolower($description), 'message thread not found') => 'message thread not found',
                    str_contains(strtolower($description), 'chat not found') => 'chat not found',
                    str_contains(strtolower($description), "can\x27t parse entities") => "can\x27t parse entities",
                    str_contains(strtolower($description), 'message is too long') => 'message is too long',
                    str_contains(strtolower($description), 'not enough rights') => 'not enough rights',
                    default => 'unclassified Telegram rejection',
                };
                Log::warning('Telegram API rejected request.', [
                    'operation_id' => $operation->id,
                    'method' => $operation->method,
                    'http_status' => $event->response->status(),
                    'description' => $safeDescription,
                ]);
            }

            $requestData = $event->request->data();
            $contentHash = $operation->notification_type === 'calendar'
                && is_string($requestData['text'] ?? null)
                ? hash('sha256', $requestData['text'])
                : null;

            $updates = [
                'status' => $accepted ? ($hasReceipt ? ($isDelete ? 'deleted' : ($isEdit ? 'edited' : 'sent')) : 'uncertain') : 'failed',
                'finished_at' => now(),
                'telegram_message_id' => is_numeric($messageId) ? (int) $messageId : $operation->telegram_message_id,
                'error_code' => $accepted ? null : (int) (data_get($result, 'error_code') ?: $event->response->status()),
                // Telegram descriptions can contain message content and are deliberately excluded.
                'error_reason' => $accepted ? ($hasReceipt ? null : 'receipt_missing') : 'telegram_api_rejected',
            ];

            if ($accepted && $contentHash !== null && Schema::hasColumn('telegram_outbound_operations', 'last_sent_content_hash')) {
                $updates['last_sent_content_hash'] = $contentHash;
            }

            $operation->update($updates);
            $this->recordDigestEvent(
                $operation,
                'telegram_response',
                $accepted ? ($hasReceipt ? 'accepted' : 'uncertain') : 'rejected',
                array_filter([
                    'http_status' => $event->response->status(),
                    'error_code' => $accepted ? null : (int) (data_get($result, 'error_code') ?: $event->response->status()),
                ], fn (mixed $value): bool => $value !== null),
            );
            $this->forget($event->request);
        });
    }

    public function failed(ConnectionFailed $event): void
    {
        $this->safely(function () use ($event): void {
            $operation = $this->operation($event->request);
            $operation?->update([
                'status' => 'uncertain',
                'finished_at' => now(),
                'error_reason' => 'connection_failed',
            ]);
            if ($operation !== null) {
                $this->recordDigestEvent($operation, 'telegram_response', 'uncertain');
            }
            $this->forget($event->request);
        });
    }

    private function recordDigestEvent(TelegramOutboundOperation $operation, string $stage, string $outcome, array $metrics = []): void
    {
        if (! in_array($operation->notification_type, self::DIGEST_TYPES, true)
            || ! is_string($operation->operation_key)
            || $operation->operation_key === '') {
            return;
        }

        app(TelegramDigestBuildJournal::class)->record(
            ['operation_key' => $operation->operation_key],
            $stage,
            $outcome,
            $metrics,
        );
    }

    private function operation(Request $request): ?TelegramOutboundOperation
    {
        $id = $this->inFlight[$request] ?? $this->inFlightByRoute[$this->routeFingerprint($request)] ?? null;

        return $id === null ? null : TelegramOutboundOperation::query()->find($id);
    }

    private function routeFingerprint(Request $request): string
    {
        $data = $request->data();

        return hash('sha256', implode('|', [
            $request->url(),
            (string) ($data['chat_id'] ?? ''),
            (string) ($data['message_thread_id'] ?? ''),
            (string) ($data['message_id'] ?? ''),
        ]));
    }

    private function forget(Request $request): void
    {
        unset($this->inFlight[$request], $this->inFlightByRoute[$this->routeFingerprint($request)]);
    }

    private function telegramMethod(Request $request): ?string
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        if (! is_string($path) || parse_url($request->url(), PHP_URL_HOST) !== 'api.telegram.org') {
            return null;
        }

        if (! preg_match('~^/bot[^/]+/([A-Za-z]+)$~', $path, $matches)) {
            return null;
        }

        $method = $matches[1];

        return in_array($method, [
            'sendMessage', 'sendRichMessage', 'sendPhoto', 'sendVideo', 'sendDocument',
            'sendAnimation', 'sendMediaGroup', 'editMessageText', 'editMessageCaption',
            'editMessageMedia', 'editMessageReplyMarkup', 'deleteMessage',
        ], true) ? $method : null;
    }

    private function bot(Request $request): string
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        foreach (['work' => 'bot_token', 'scheduled' => 'scheduled_bot_token', 'analytics' => 'analytics_bot_token'] as $name => $config) {
            $token = config('services.telegram.'.$config);
            if (is_string($token) && $token !== '' && str_starts_with($path, '/bot'.$token.'/')) {
                return $name;
            }
        }

        return 'unknown';
    }

    private function notificationType(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 35) as $frame) {
            $class = $frame['class'] ?? '';
            if (str_ends_with($class, 'TelegramWorkWebhookController')) {
                $method = $frame['function'] ?? '';
                if (str_contains($method, 'DayOff')) {
                    return 'day_off';
                }
                if (str_contains($method, 'Access')) {
                    return 'user_access';
                }
                if (str_contains($method, 'WorkControl')) {
                    return 'scheduled_control';
                }
                if (str_contains($method, 'PrivateFallback')) {
                    return 'assistant';
                }
            }
            foreach ([
                'DayOffRequestTelegramService' => 'day_off',
                'VacationRequestTelegramService' => 'vacation',
                'InventoryRequestTelegramService' => 'inventory',
                'StaffFormTelegramService' => 'staff_form',
                'TelegramUserNotificationService' => 'user_access',
                'TaskTelegramNotificationService' => 'task',
                'TelegramAssistantService' => 'assistant',
                'TelegramInstructionAutoReplyService' => 'instruction',
                'DeliverScheduledTelegramMessage' => 'scheduled_control',
                'DeliverScheduledControlSummary' => 'scheduled_control_summary',
                'TelegramScheduledInboundProcessor' => 'scheduled_control',
                'DeliverMobilityAlert' => 'mobility_alert',
                'MobilityAdminAlertsCommand' => 'mobility_admin_alert',
                'TelegramEveningIntelligenceSendCommand' => 'evening_intelligence',
                'TelegramLinenDefectReportCommand' => 'linen_defect',
                'MobilityDigestCommand' => 'morning_digest',
                'SendTomorrowCalendarEventsNotification' => 'calendar',
                'TelegramApartmentHandoffSendCommand' => 'apartment_handoff',
            ] as $caller => $type) {
                if (str_ends_with($class, $caller)) {
                    return $type;
                }
            }
        }

        return 'other';
    }

    private function sourceReference(): ?array
    {
        $fallback = null;
        foreach (debug_backtrace(0, 35) as $frame) {
            foreach ($frame['args'] ?? [] as $argument) {
                if (! $argument instanceof Model || $argument->getKey() === null) {
                    continue;
                }

                $reference = ['type' => class_basename($argument), 'id' => (string) $argument->getKey()];
                if ($reference['type'] !== 'User') {
                    return $reference;
                }
                $fallback ??= $reference;
            }
        }

        return $fallback;
    }

    private function districtForChat(?string $chatId): ?string
    {
        if ($chatId === null || $chatId === '') {
            return null;
        }

        $match = null;
        foreach (config('services.telegram.digest_districts', []) as $district => $route) {
            if (is_array($route) && (string) ($route['chat_id'] ?? '') === $chatId) {
                if ($match !== null) {
                    return null;
                }
                $match = (string) $district;
            }
        }

        return $match;
    }

    private function safely(callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            // Monitoring must never change the existing Telegram delivery path.
            Log::warning('Telegram outbound monitoring unavailable.', ['error' => class_basename($exception)]);
        }
    }
}
