<?php

namespace App\Console\Commands;

use App\Models\TelegramOutboundOperation;
use App\Services\Calendar\WeeklyDaysOffDigestService;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOutboundMonitor;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class TelegramWeeklyDaysOffSendCommand extends Command
{
    protected $signature = 'telegram:weekly-days-off-send';

    protected $description = 'Безопасно отправить еженедельную сводку выходных';

    public function handle(WeeklyDaysOffDigestService $service, TelegramOutboundMonitor $monitor, TelegramBotService $telegram): int
    {
        if (! (bool) config('services.telegram.weekly_days_off_enabled', false)) {
            $this->error('Автоматическая отправка еженедельной сводки выключена.');

            return self::FAILURE;
        }

        $chatId = config('services.telegram.weekly_days_off_chat_id');

        if (! is_string($chatId) || trim($chatId) === '') {
            $this->error('Не настроен чат еженедельной сводки.');

            return self::FAILURE;
        }

        $weekStart = CarbonImmutable::now('Europe/Rome')->next(Carbon::MONDAY)->startOfDay();
        $message = $service->render($service->build($weekStart));
        $threadId = config('services.telegram.weekly_days_off_thread_id');
        $context = [
            'operation_key' => 'calendar:weekly-days-off:'.$weekStart->toDateString(),
            'notification_type' => 'calendar',
            'method' => 'sendMessage',
            'bot' => 'work',
            'chat_id' => $chatId,
            'message_thread_id' => filled($threadId) ? (string) $threadId : null,
            'source_type' => 'EmployeeCalendarWeek',
            'source_id' => $weekStart->toDateString(),
            'scheduled_for' => CarbonImmutable::now('Europe/Rome'),
        ];

        try {
            if (! Schema::hasTable('telegram_outbound_operations')) {
                $this->error('Журнал исходящих операций недоступен; отправка отменена.');

                return self::FAILURE;
            }

            if (! $monitor->reserveExpected($context)) {
                $alreadyRecorded = TelegramOutboundOperation::query()
                    ->where('operation_key', $context['operation_key'])
                    ->exists();

                if ($alreadyRecorded) {
                    $this->info('Операция за эту неделю уже зарезервирована; повторная отправка пропущена.');

                    return self::SUCCESS;
                }

                $this->error('Не удалось зарезервировать отправку в журнале операций.');

                return self::FAILURE;
            }

            $messageId = $monitor->withContext(
                $context,
                fn () => $telegram->sendMessage(
                    chatId: $chatId,
                    text: $message,
                    threadId: filled($threadId) ? (string) $threadId : null,
                ),
            );
        } catch (Throwable $exception) {
            Log::warning('Weekly days-off Telegram delivery failed.', [
                'error' => class_basename($exception),
            ]);
            $this->error('Отправка сводки не подтверждена.');

            return self::FAILURE;
        }

        if (! is_int($messageId)) {
            $this->error('Telegram не подтвердил отправку сводки.');

            return self::FAILURE;
        }

        $this->info('Еженедельная сводка отправлена.');

        return self::SUCCESS;
    }
}
