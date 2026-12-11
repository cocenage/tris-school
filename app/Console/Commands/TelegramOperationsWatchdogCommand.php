<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramDeliveryCenter;
use App\Services\Telegram\TelegramOperationsStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class TelegramOperationsWatchdogCommand extends Command
{
    protected $signature = 'telegram:operations-watchdog {--infrastructure : Also inspect local systemd and queue health}';

    protected $description = 'Read-only operational health check; exit 0 healthy, 1 incident, 2 incomplete or degraded';

    public function handle(TelegramOperationsStatus $operations): int
    {
        $now = CarbonImmutable::now('Europe/Rome');
        try {
            $delivery = app(TelegramDeliveryCenter::class)->snapshot($now);
            $status = $operations->snapshot($now, $delivery);
            $morning = [];
            foreach ($delivery['slots'] as $slot) {
                if ($slot['type'] !== 'morning_digest') {
                    continue;
                }
                $district = (string) ($slot['district'] ?? '');
                if (! preg_match('/^[a-z0-9_-]{1,40}$/D', $district)) {
                    continue;
                }
                $value = $slot['status'];
                if (($slot['due'] ?? null) instanceof CarbonImmutable && $slot['due']->addMinutes(10)->lt($now)) {
                    $value = match ($value) {
                        'expected' => 'missed',
                        'pending' => 'uncertain',
                        default => $value,
                    };
                }
                $morning[$district] = in_array($value, ['sent', 'edited', 'failed', 'missed', 'skipped', 'uncertain', 'expected', 'pending', 'unmonitored'], true)
                    ? $value : 'unknown';
            }
            ksort($morning);
            $incomplete = count($morning) !== 5 || ! $delivery['journal_available'] || filled($delivery['source_error']);
            $state = $status['state'];
            if ($state === 'ok' && ($incomplete || ! $status['coverage_complete'])) {
                $state = 'warning';
            }
            if (! in_array($state, ['ok', 'warning', 'incident'], true)) {
                $state = 'warning';
            }
            $result = [
                'checked_at' => $now->toIso8601String(),
                'state' => $state,
                'summary_problems' => (int) $status['summary_problems'],
                'oks_problems' => (int) $status['oks_problems'],
                'opening' => $status['opening'],
                'bots' => $status['bots'],
                'coverage_complete' => ! $incomplete && $status['coverage_complete'],
                'morning_districts' => $morning,
            ];
            if (app()->environment('testing')) {
                $result['_debug_delivery_slots'] = count($delivery['slots'] ?? []);
                $result['_debug_delivery_class'] = get_class(app(TelegramDeliveryCenter::class));
            }
        } catch (Throwable $error) {
            // Never print exception messages, credentials, chat IDs or message bodies.
            $result = [
                'checked_at' => $now->toIso8601String(),
                'state' => 'warning',
                'coverage_complete' => false,
                'error' => 'snapshot_unavailable',
            ];
        }
        if ($this->option('infrastructure')) {
            $infra = app(\App\Services\Telegram\TelegramInfrastructureHealth::class)->snapshot();
            $result['infrastructure'] = $infra;
            $result['state'] = $infra['state'] === 'incident' || $result['state'] === 'incident'
                ? 'incident' : ($infra['state'] === 'warning' || $result['state'] === 'warning' ? 'warning' : 'ok');
        }
        $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return match ($result['state']) {
            'ok' => self::SUCCESS,
            'incident' => self::FAILURE,
            default => 2,
        };
    }
}
