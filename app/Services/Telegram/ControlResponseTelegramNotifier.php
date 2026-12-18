<?php

namespace App\Services\Telegram;

use App\Models\ControlResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ControlResponseTelegramNotifier
{
    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly TelegramOutboundMonitor $outbound,
    ) {}

    public function notifyAfterCommit(int $responseId): void
    {
        try {
            DB::afterCommit(fn () => $this->send($responseId));
        } catch (Throwable $exception) {
            $this->logFailure($responseId, $exception);
        }
    }

    private function send(int $responseId): void
    {
        try {
            $response = ControlResponse::query()
                ->with(['cleaner', 'supervisor', 'apartment', 'control'])
                ->whereKey($responseId)
                ->where('status', ControlResponse::STATUS_SENT)
                ->first();

            $chatId = (string) ($response?->cleaner?->telegram_id ?? '');
            if ($response === null || ! filled($chatId)) {
                return;
            }

            $context = [
                'operation_key' => 'control-response:'.$response->getKey().':recipient:'.$response->cleaner_id,
                'notification_type' => 'control_completed',
                'method' => 'sendMessage',
                'bot' => 'work',
                'chat_id' => $chatId,
                'source_type' => ControlResponse::class,
                'source_id' => (string) $response->getKey(),
            ];

            if (! $this->outbound->reserveExpected($context)) {
                return;
            }

            $message = implode("\n", [
                '✅ <b>Завершён контроль качества</b>',
                'Проверил: '.e($response->supervisor?->name ?? 'Не установлено'),
                'Объект: '.e($response->apartment?->name ?? 'Не установлено'),
                'Контроль: '.e($response->control?->name ?? 'Не установлено'),
                'Дата: '.e($response->inspection_date?->format('d.m.Y') ?? 'Не установлена'),
                'Зона: '.e($response->result_zone_label),
                'Оценка: '.e((string) $response->score_percent).'%',
                'Штрафные баллы: '.e((string) $response->penalty_points),
            ]);
            $miniAppUrl = secure_url(route('landing.page', [
                'control_response' => $response->getKey(),
            ], false));
            $replyMarkup = [
                'inline_keyboard' => [[[
                    'text' => 'Открыть результат',
                    'web_app' => ['url' => $miniAppUrl],
                ]]],
            ];

            $messageId = $this->outbound->withContext(
                $context,
                fn () => $this->telegram->sendWorkControlMessage($chatId, $message, replyMarkup: $replyMarkup),
            );

            if (! $messageId) {
                Log::warning('Control result Telegram notification has no confirmed receipt.', [
                    'control_response_id' => $response->getKey(),
                ]);
            }
        } catch (Throwable $exception) {
            $this->logFailure($responseId, $exception);
        }
    }

    private function logFailure(int $responseId, Throwable $exception): void
    {
        Log::warning('Control result Telegram notification failed.', [
            'control_response_id' => $responseId,
            'exception' => class_basename($exception),
        ]);
    }
}
