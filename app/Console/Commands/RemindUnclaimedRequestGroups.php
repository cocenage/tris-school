<?php

namespace App\Console\Commands;

use App\Models\RequestWorkflow;
use App\Services\Forms\RequestWorkflowService;
use App\Services\Telegram\TelegramBotService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RemindUnclaimedRequestGroups extends Command
{
    protected $signature = 'requests:remind-unclaimed';
    protected $description = 'Remind supervisors about unclaimed requests before shift end';

    public function handle(): int
    {
        if (!RequestWorkflowService::available() || !Schema::hasTable('request_group_reminders')) {
            return self::SUCCESS;
        }
        $chat = (string) config('request-groups.reminder_chat_id');
        $thread = (string) config('request-groups.reminder_thread_id');
        $endTime = (string) config('request-groups.shift_end');
        if (!preg_match('/^-100\d+$/D', $chat) || !ctype_digit($thread) || (int) $thread < 1
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $endTime)) {
            return self::SUCCESS;
        }
        $now = CarbonImmutable::now('Europe/Rome');
        $end = $now->setTimeFromTimeString($endTime);
        if ($now->lt($end->subHour()) || $now->gte($end)) return self::SUCCESS;

        $kinds = array_keys(\App\Services\Forms\RequestLifecycle::TYPES);
        $count = RequestWorkflow::whereIn('kind', $kinds)->where(fn ($query) => $query->where('stage', 'new')
            ->orWhere(fn ($unassigned) => $unassigned->where('stage', 'working')->whereNull('responsible_id')))->count();
        if (!$count) return self::SUCCESS;

        // Reserve before sending. An interrupted or uncertain send requires manual review.
        $reserved = DB::table('request_group_reminders')->insertOrIgnore([
            'shift_date' => $now->toDateString(), 'status' => 'uncertain', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (!$reserved) return self::SUCCESS;

        $messageId = app(TelegramBotService::class)->sendMessage($chat,
            "⚠️ До конца смены остался час.\nЗаявок ещё не взяли в работу: <b>{$count}</b>.\nОткройте заявки и проверьте, что требует внимания.",
            $thread);
        if ($messageId) {
            DB::table('request_group_reminders')->where('shift_date', $now->toDateString())
                ->update(['status' => 'sent', 'updated_at' => now()]);
        }
        return self::SUCCESS;
    }
}
