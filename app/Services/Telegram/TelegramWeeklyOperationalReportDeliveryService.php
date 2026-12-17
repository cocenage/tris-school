<?php

namespace App\Services\Telegram;

use InvalidArgumentException;
use RuntimeException;

class TelegramWeeklyOperationalReportDeliveryService
{
    public function __construct(
        private readonly TelegramWeeklyOperationalReportBuilder $builder,
        private readonly TelegramWeeklyOperationalReportFormatter $formatter,
        private readonly TelegramBotService $telegram,
        private readonly TelegramOutboundMonitor $monitor,
    ) {}

    public function send(string $week, ?string $chatId, ?string $threadId = null): array
    {
        if (! config('services.telegram.weekly_operational_report_enabled', false)) {
            return ['sent' => false, 'skipped' => 'disabled'];
        }
        if (! filled($chatId)) {
            throw new InvalidArgumentException('An explicit --chat-id is required.');
        }

        $summary = $this->builder->build($week);
        if (! $summary['has_data']) {
            return ['sent' => false, 'skipped' => 'no_data'];
        }

        $markdown = $this->formatter->richMessage($summary);
        $fallback = $this->formatter->fallbackHtml($summary);
        if (mb_strlen($fallback) > 3900) {
            throw new RuntimeException('Weekly report exceeds the safe Telegram message size.');
        }

        $period = $summary['period'];
        $operationKey = 'weekly_operational_report:'.$period['start'].':'.hash('sha256', implode('|', [$chatId, $threadId ?? '']));
        $context = [
            'operation_key' => $operationKey,
            'notification_type' => 'weekly_operational_report',
            'bot' => 'analytics', 'chat_id' => (string) $chatId,
            'message_thread_id' => filled($threadId) ? (string) $threadId : null,
            'source_type' => 'weekly_operational_report', 'source_id' => $period['start'],
        ];
        if (! $this->monitor->reserveExpected($context)) {
            return ['sent' => false, 'skipped' => 'already_reserved_or_monitor_unavailable'];
        }

        $messageId = $this->monitor->withContext($context, fn () => $this->telegram->sendAnalyticsRichMessage(
            chatId: (string) $chatId,
            richMessage: $markdown,
            fallbackHtml: $fallback,
            threadId: filled($threadId) ? (string) $threadId : null,
        ));

        return ['sent' => $messageId !== null, 'message_id' => $messageId];
    }
}
