<?php

namespace App\Console\Commands;

use App\Models\TelegramScheduledMessageDelivery;
use App\Services\Telegram\OksControlSchedule;
use App\Services\Telegram\TelegramOksControlCards;
use App\Services\Telegram\TelegramPollingHealthMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class OksWatchdogCommand extends Command
{
    protected $signature = 'ops:oks-watchdog {--repair : Retry existing OKS message edits directly}';

    protected $description = 'Check Work polling and current-day OKS card convergence independently of the scheduler and queue';

    public function handle(TelegramPollingHealthMonitor $health, TelegramOksControlCards $cards): int
    {
        $repair = (bool) $this->option('repair');
        $lock = null;
        try {
            $cache = Cache::store('file');
            if ($repair) {
                $lock = $cache->lock('ops:oks-watchdog:run', 180);
                if (! $lock->get()) {
                    $this->warn('Another watchdog run is active.');

                    return self::SUCCESS;
                }
            }

            $poll = $health->snapshot('work');
            $pollEnabled = (bool) config('services.telegram.work_polling_enabled', false);
            $lastSuccess = $poll['last_success_at'];
            $age = $lastSuccess === null ? null : max(0, now()->timestamp - $lastSuccess);
            $pollBad = $pollEnabled && ($age === null || $age > 360);
            $this->line('Work polling: '.($pollEnabled ? $poll['status'] : 'disabled').'; last successful cycle age (seconds): '.($age ?? 'unknown'));
            if ($pollBad) {
                $this->warn('Work polling stale; inspect php artisan telegram:polling-health and scheduler logs. No poll locks or offsets were changed.');
            }

            $day = CarbonImmutable::now('Europe/Rome')->startOfDay();
            $deliveries = TelegramScheduledMessageDelivery::query()
                ->where('bot_type', 'work')->where('status', 'sent')
                ->whereIn('control_type', array_keys(OksControlSchedule::LABELS))
                ->whereNotNull('telegram_message_id')
                ->where('scheduled_for', '>=', $day->format('Y-m-d H:i:s'))
                ->where('scheduled_for', '<', $day->addDay()->format('Y-m-d H:i:s'))
                ->orderBy('id')->get();

            $remaining = 0;
            $attempted = 0;
            foreach ($deliveries as $delivery) {
                if (! $delivery->responses()->where('classification_reason', 'like', 'oks_card:%')->exists()) {
                    continue;
                }

                $hash = $cards->payload($delivery)['render_hash'];
                if ($delivery->render_hash === $hash) {
                    continue;
                }

                $remaining++;
                $this->warn('OKS card out of sync: delivery '.$delivery->id);
                if (! $repair || $attempted >= 3) {
                    continue;
                }

                // Separate budget for each expected rendering. A later answer may
                // legitimately change the expected rendering and start a new budget.
                $key = 'ops:oks-watchdog:'.$delivery->id.':'.hash('sha256', (string) $hash);
                $attempts = (int) $cache->get($key.':attempts', 0);
                if ($attempts >= 3 || ! $cache->add($key.':cooldown', true, 300)) {
                    continue;
                }

                $cache->put($key.':attempts', $attempts + 1, 86400);
                $attempted++;
                if ($cards->sync($delivery)) {
                    $delivery->refresh();
                    if ($delivery->render_hash === $cards->payload($delivery)['render_hash']) {
                        $remaining--;
                        $this->info('OKS card synchronized: delivery '.$delivery->id);
                    }
                }
            }

            $this->line('OKS cards still out of sync: '.$remaining.'; edit attempts: '.$attempted);

            return $pollBad || $remaining > 0 ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Watchdog failed: '.class_basename($error));

            return self::FAILURE;
        } finally {
            if ($lock !== null) {
                $lock->release();
            }
        }
    }
}
