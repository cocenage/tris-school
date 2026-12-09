<?php

namespace App\Console\Commands;

use App\Models\TelegramOutboundOperation;
use App\Services\Telegram\TelegramDistrictRouteRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

class MobilityDigestRecoveryCommand extends Command
{
    protected $signature = 'mobility:digest-recover {--apply : Send eligible district digests}';

    protected $description = 'Preview or recover unattempted current-day district morning digests';

    private const DISTRICTS = ['navigli', 'lodi', 'lambrate', 'como', 'certosa'];

    public function handle(TelegramDistrictRouteRegistry $routes): int
    {
        $now = CarbonImmutable::now('Europe/Rome');
        $date = $now->toDateString();
        if (! $this->withinWindow($now)) {
            $this->info('Outside morning recovery window (08:10–09:00 Europe/Rome).');

            return self::SUCCESS;
        }

        try {
            if ($this->option('apply')) {
                $from = config('services.telegram.morning_recovery_from');
                if (! is_string($from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)
                    || CarbonImmutable::createFromFormat('!Y-m-d', $from, 'Europe/Rome')->toDateString() !== $from
                    || $from > $date || ! filled(config('services.telegram.analytics_bot_token'))) {
                    $this->error('Morning recovery is not armed or the bot is not configured.');

                    return self::FAILURE;
                }
            }

            if (! Schema::hasTable('telegram_outbound_operations')) {
                $this->error('Delivery journal is unavailable.');

                return self::FAILURE;
            }
            $configured = $routes->routes()->keyBy('key');
            $keys = array_map(fn ($district) => 'morning_digest:'.$date.':'.$district, self::DISTRICTS);
            $records = TelegramOutboundOperation::query()->whereIn('operation_key', $keys)->get()->keyBy('operation_key');
            $failed = false;
            foreach (self::DISTRICTS as $district) {
                if (! $configured->has($district)) {
                    $this->warn($district.': route unavailable');
                    $failed = true;
                    continue;
                }
                $operation = $records->get('morning_digest:'.$date.':'.$district);
                $eligible = $operation === null || (
                    $operation->status === 'expected' && $operation->attempts === 0
                    && $operation->attempted_at === null && $operation->telegram_message_id === null
                );
                if (! $eligible) {
                    $this->line($district.': blocked (existing delivery record)');
                    continue;
                }
                $this->line($district.': eligible');
                if (! $this->option('apply')) {
                    continue;
                }
                // Do not start another send after the window has closed.
                if (! $this->withinWindow(CarbonImmutable::now('Europe/Rome'))
                    || CarbonImmutable::now('Europe/Rome')->toDateString() !== $date) {
                    break;
                }
                try {
                    // The sender repeats the eligibility check with an atomic claim.
                    if ($this->call('mobility:digest', ['--date' => $date, '--district' => $district]) !== self::SUCCESS) {
                        $failed = true;
                    }
                } catch (Throwable) {
                    $this->error($district.': recovery failed');
                    $failed = true;
                }
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Recovery unavailable; no further sends attempted.');

            return self::FAILURE;
        }
    }

    private function withinWindow(CarbonImmutable $now): bool
    {
        return $now->gte($now->startOfDay()->setTime(8, 10))
            && $now->lt($now->startOfDay()->setTime(9, 1));
    }
}
