<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramScheduledMessageDeliveryService;
use Illuminate\Console\Command;

class TelegramScheduledMessagesSendCommand extends Command
{
    protected $signature = 'telegram:scheduled-messages-send {--supervised : Dedicated systemd delivery scheduler}';

    protected $description = 'Send configured Telegram scheduled messages that are due';

    public function handle(TelegramScheduledMessageDeliveryService $deliveries): int
    {
        $dedicated = (bool) config('services.telegram.scheduled_delivery_systemd_enabled', false);
        if ($this->option('supervised') && ! $dedicated) {
            $this->info('Dedicated delivery scheduler is disabled.');

            return self::SUCCESS;
        }
        if ($dedicated && ! $this->option('supervised')) {
            $this->error('Dedicated delivery scheduler owns this command.');

            return self::FAILURE;
        }
        $result = $deliveries->sendDue();

        $this->line(sprintf(
            'Due: %d; queued: %d; failed: %d; duplicate: %d',
            $result['due'],
            $result['queued'],
            $result['failed'],
            $result['duplicate'],
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
