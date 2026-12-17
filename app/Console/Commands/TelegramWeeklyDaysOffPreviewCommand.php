<?php

namespace App\Console\Commands;

use App\Services\Calendar\WeeklyDaysOffDigestService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

class TelegramWeeklyDaysOffPreviewCommand extends Command
{
    protected $signature = 'telegram:weekly-days-off-preview {--date= : Любая дата недели для предпросмотра}';

    protected $description = 'Показать read-only Telegram-сводку выходных на неделю';

    public function handle(WeeklyDaysOffDigestService $service): int
    {
        try {
            $date = $this->option('date');
            $digest = $service->build(is_string($date) && $date !== '' ? $date : null);
        } catch (InvalidArgumentException) {
            $this->error('Не удалось разобрать дату предпросмотра.');

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Не удалось построить сводку. Проверьте доступность календарных таблиц.');

            return self::FAILURE;
        }

        $this->line($service->render($digest));

        return self::SUCCESS;
    }
}
