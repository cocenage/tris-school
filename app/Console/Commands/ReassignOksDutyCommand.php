<?php

namespace App\Console\Commands;

use App\Jobs\RefreshTelegramOksOpening;
use App\Models\TelegramScheduledMessageDelivery;
use App\Models\User;
use App\Services\Telegram\ScheduledControlTypes;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramShiftOpening;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class ReassignOksDutyCommand extends Command
{
    protected $signature = 'telegram:oks-reassign {username} {districts*} {--apply : Save the assignment; otherwise preview only}';

    protected $description = 'Reassign already active districts of today’s OKS opening to an eligible duty officer';

    public function handle(TelegramShiftOpening $service, TelegramBotService $telegram): int
    {
        $day = CarbonImmutable::now('Europe/Rome')->startOfDay();
        $username = strtolower(ltrim(trim((string) $this->argument('username')), '@'));
        $districts = array_values(array_unique(array_map('strtolower', $this->argument('districts'))));
        if (! preg_match('/^[a-z0-9_]{5,32}$/D', $username)
            || array_diff($districts, array_keys(ScheduledControlTypes::DISTRICTS)) !== []) {
            $this->error('Invalid username or district.');

            return self::FAILURE;
        }
        try {
            $target = User::query()->activeStaff()->whereIn('role', ['admin', 'supervisor'])
                ->whereRaw('LOWER(telegram_username) = ?', [$username])
                ->whereNotNull('telegram_id')->where('telegram_id', '!=', '')->sole();
            $opening = TelegramScheduledMessageDelivery::query()->where('bot_type', 'work')
                ->where('control_type', ScheduledControlTypes::SHIFT_OPENING)->where('status', 'sent')
                ->where('scheduled_for', '>=', $day->format('Y-m-d H:i:s'))
                ->where('scheduled_for', '<', $day->addDay()->format('Y-m-d H:i:s'))
                ->sole();
            if (! $service->canMark($opening, $target)) {
                $this->error('Opening or target is not eligible.');

                return self::FAILURE;
            }
            $rows = [];
            foreach ($districts as $district) {
                $old = (int) ($opening->sequence_context['opening_draft'][$district] ?? 0);
                if ($old <= 0) {
                    $this->error('District is not active: '.$district);

                    return self::FAILURE;
                }
                $rows[] = [ScheduledControlTypes::DISTRICTS[$district], User::find($old)?->name ?? (string) $old, $target->name.' (@'.$username.')'];
            }
            $this->info('OKS · '.$day->toDateString());
            $this->table(['District', 'Current', 'New'], $rows);
            if (! $this->option('apply')) {
                $this->info('Preview only. Add --apply to save.');

                return self::SUCCESS;
            }
            $service->reassignToday($opening, $districts, $target);
        } catch (Throwable $exception) {
            $this->error('Reassignment failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Assignments saved.');
        if (! $service->syncQuick($opening, $telegram)) {
            try {
                RefreshTelegramOksOpening::dispatch((int) $opening->id);
            } catch (Throwable) {
                // The assignment is already committed; do not report it as rolled back.
            }
            $this->warn('Telegram edit not confirmed; assignments remain saved.');

            return self::FAILURE;
        }
        $this->info('Telegram card updated.');

        return self::SUCCESS;
    }
}
