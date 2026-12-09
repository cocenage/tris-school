<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramInfrastructureHealth;
use App\Services\Telegram\TelegramOperationsAlert;
use App\Services\Telegram\TelegramOperationsStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class TelegramOperationsAlertsCommand extends Command
{
    protected $signature = 'telegram:operations-alerts {--apply : Persist administrator notices} {--infrastructure : Inspect the local VPS}';

    protected $description = 'Preview or publish deduplicated administrator incident notices';

    public function handle(TelegramOperationsStatus $status, TelegramInfrastructureHealth $infra, TelegramOperationsAlert $alerts): int
    {
        if ($this->option('apply') && ! config('services.telegram.operations_alerts_enabled', false)) {
            $this->info('Operations alerts are disabled.');

            return self::SUCCESS;
        }
        try {
            $now = CarbonImmutable::now('Europe/Rome');
            $operational = $status->snapshot($now);
            $incident = $operational['state'] === 'incident';
            if ($this->option('infrastructure')) {
                $incident = $infra->snapshot()['state'] === 'incident' || $incident;
            }
            if (! $incident) {
                $this->info('No confirmed incident; no alert published.');

                return self::SUCCESS;
            }
            if (! $this->option('apply')) {
                $this->info('Incident present; preview only.');

                return self::SUCCESS;
            }
            $this->line(json_encode($alerts->deliver($now), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Operations alert unavailable.');

            return self::FAILURE;
        }
    }
}
