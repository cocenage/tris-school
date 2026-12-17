<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramWeeklyOperationalReportBuilder;
use App\Services\Telegram\TelegramWeeklyOperationalReportFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

class TelegramWeeklyOperationalReportPreviewCommand extends Command
{
    protected $signature = 'telegram:weekly-operational-report-preview {--week= : Any date in the week (YYYY-MM-DD)} {--json}';

    protected $description = 'Read-only preview of the weekly operational management report';

    public function handle(TelegramWeeklyOperationalReportBuilder $builder, TelegramWeeklyOperationalReportFormatter $formatter): int
    {
        try {
            $week = $this->option('week') ?: CarbonImmutable::now('Europe/Rome')->startOfWeek()->subWeek()->toDateString();
            $summary = $builder->build($week);
            $this->line($this->option('json')
                ? json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
                : $formatter->richMessage($summary)['markdown']);

            return self::SUCCESS;
        } catch (InvalidArgumentException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
