<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramOksShiftAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class TelegramOksShiftOpenCommand extends Command
{
    protected $signature = 'telegram:oks-shift-open';

    protected $description = 'Send the daily OКС shift opening message when assignments are enabled';

    public function handle(TelegramOksShiftAssignmentService $shifts): int
    {
        $result = $shifts->openShiftForDate(CarbonImmutable::now('Europe/Rome'));
        $this->line('OКС shift opening: '.$result);

        return in_array($result, ['sent', 'duplicate', 'disabled'], true) ? self::SUCCESS : self::FAILURE;
    }
}
