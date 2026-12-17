<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramWeeklyOperationalReportDeliveryService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class TelegramWeeklyOperationalReportSendCommand extends Command
{
    protected $signature = 'telegram:weekly-operational-report-send {--week=} {--chat-id= : Explicit Telegram destination; no default recipient is configured} {--thread-id=}';

    protected $description = 'Send a weekly operational report when explicitly enabled and given a destination';

    public function handle(TelegramWeeklyOperationalReportDeliveryService $delivery): int
    {
        try {
            $week = $this->option('week') ?: CarbonImmutable::now('Europe/Rome')->startOfWeek()->subWeek()->toDateString();
            $result = $delivery->send($week, $this->option('chat-id'), $this->option('thread-id'));
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return ($result['sent'] ?? false) || isset($result['skipped']) ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $error) {
            $this->error('Weekly report could not be sent: '.class_basename($error));

            return self::FAILURE;
        }
    }
}
