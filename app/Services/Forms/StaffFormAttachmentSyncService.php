<?php

namespace App\Services\Forms;

use App\Jobs\DeliverStaffFormAttachment;
use App\Jobs\ReconcileStaffFormAttachments;
use App\Models\FeedbackSuggestion;
use App\Models\SalaryQuestion;
use App\Models\ScheduleQuestion;
use App\Models\StaffFormAttachmentSync;
use App\Models\StaffTextQuestion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class StaffFormAttachmentSyncService
{
    public static function model(string $kind): string
    {
        return match ($kind) {
            'salary' => SalaryQuestion::class,
            'schedule' => ScheduleQuestion::class,
            'feedback' => FeedbackSuggestion::class,
            default => abort(404),
        };
    }

    public static function telegram(string $kind): TelegramStaffTextQuestionService
    {
        return app(match ($kind) {
            'salary' => TelegramSalaryQuestionService::class,
            'schedule' => TelegramScheduleQuestionService::class,
            'feedback' => TelegramFeedbackSuggestionService::class,
            default => abort(404),
        });
    }

    public static function lockKey(string $kind, int $id): string
    {
        return 'staff-text-delivery:'.$kind.':'.$id;
    }

    public static function chatId(string $kind): string
    {
        $chatId = config('services.staff_forms.'.$kind.'_chat_id');

        return filled($chatId) ? (string) $chatId : (string) config('services.staff_forms.chat_id', '');
    }

    public static function find(string $kind, int $id): ?StaffFormAttachmentSync
    {
        return StaffFormAttachmentSync::query()->where('kind', $kind)->where('request_id', $id)->first();
    }

    /** Do not adopt historical cards: their attachment receipts may not exist. */
    public function publish(string $kind, StaffTextQuestion $record): void
    {
        $sync = Cache::lock(self::lockKey($kind, $record->id), 120)->block(5, function () use ($kind, $record): ?StaffFormAttachmentSync {
            $record->refresh();
            $sync = self::find($kind, $record->id);
            if (! $sync && ! $record->telegram_source_message_id) {
                $sync = StaffFormAttachmentSync::query()->firstOrCreate([
                    'kind' => $kind, 'request_id' => $record->id,
                ], ['state' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()]);
            }
            self::telegram($kind)->sendCreated($record);
            $record->refresh();
            return $sync && $record->telegram_source_message_id && $sync->state === 'pending' ? $sync : null;
        });
        if ($sync) {
            foreach ($record->attachments ?? [] as $file) {
                DeliverStaffFormAttachment::dispatch($kind, $record->id, DeliverStaffFormAttachment::fingerprint($file))->afterCommit();
            }
            // The manifest survives a crash halfway through queueing files.
            $this->schedule($sync);
        }
    }

    public function schedule(StaffFormAttachmentSync $sync): void
    {
        try {
            ReconcileStaffFormAttachments::dispatch($sync->id)->afterCommit();
        } catch (\Throwable $exception) {
            Log::warning('Staff form attachment reconciliation deferred.', ['sync_id' => $sync->id]);
        }
    }

}
