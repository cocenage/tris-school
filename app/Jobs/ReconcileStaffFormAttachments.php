<?php

namespace App\Jobs;

use App\Models\StaffFormAttachmentSync;
use App\Models\TelegramOutboundOperation;
use App\Services\Forms\StaffFormAttachmentSyncService as Sync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ReconcileStaffFormAttachments implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 70;
    public int $uniqueFor = 120;

    public function __construct(public int $syncId) {}

    public function uniqueId(): string
    {
        return (string) $this->syncId;
    }

    public function handle(): void
    {
        $sync = StaffFormAttachmentSync::query()->find($this->syncId);
        if (! $sync || $sync->state !== 'pending') {
            return;
        }

        $uploads = [];
        Cache::lock(Sync::lockKey($sync->kind, $sync->request_id), 120)->block(5, function () use ($sync, &$uploads): void {
            $sync->refresh();
            if ($sync->state !== 'pending') {
                return;
            }
            $model = Sync::model($sync->kind);
            $record = $model::query()->find($sync->request_id);
            if (! $record) {
                $this->attention($sync, 'request_missing');
                return;
            }
            // Retry only via the existing reserved initial-card transport.
            if (! $record->telegram_source_message_id) {
                try {
                    Sync::telegram($sync->kind)->sendCreated($record);
                    $record->refresh();
                } catch (\Throwable $exception) {
                    Log::warning('Staff attachment source still unavailable.', ['sync_id' => $sync->id]);
                }
                if (! $record->telegram_source_message_id) {
                    $this->retry($sync, 'source_unconfirmed');
                    return;
                }
                $sync->update(['attempts' => 0]);
            }
            if ((string) $record->telegram_source_chat_id !== (string) config('services.staff_forms.chat_id')
                || (string) $record->telegram_source_thread_id !== (string) config('services.staff_forms.'.$sync->kind.'_thread_id')) {
                $this->attention($sync, 'destination_changed');
                return;
            }

            $prefix = 'staff-attachment:'.$sync->kind.':'.$record->id.':';
            $desired = collect($record->attachments ?? [])->keyBy(fn ($file) => $prefix.DeliverStaffFormAttachment::fingerprint($file));
            $receipts = TelegramOutboundOperation::query()->where('notification_type', 'staff_form_attachment')
                ->where('source_type', class_basename($record))->where('source_id', (string) $record->id)
                ->where('operation_key', 'like', $prefix.'%')->get()->keyBy('operation_key');

            // Upload only known-missing files. Failed or ambiguous uploads remain visible for review.
            $pending = false;
            $attention = null;
            foreach ($desired as $key => $file) {
                $receipt = $receipts->get($key);
                if ($receipt && ((string) $receipt->chat_id !== (string) $record->telegram_source_chat_id
                    || (string) $receipt->message_thread_id !== (string) $record->telegram_source_thread_id)) {
                    $attention = 'destination_changed';
                    continue;
                }
                if ($receipt?->status === 'sent' && $receipt->telegram_message_id) {
                    continue;
                }
                $path = (string) ($file['path'] ?? '');
                if (! str_starts_with($path, 'staff-forms/'.$sync->kind.'/') || str_contains($path, '..')
                    || str_contains($path, '\\') || ! Storage::disk('public')->exists($path)) {
                    $attention = 'file_missing';
                    continue;
                }
                if (! $receipt || ($receipt->status === 'expected' && $receipt->attempts < 3)) {
                    if (! $receipt?->scheduled_for?->isFuture()) {
                        $uploads[] = DeliverStaffFormAttachment::fingerprint($file);
                    }
                    $pending = true;
                    continue;
                }
                $attention = 'upload_unconfirmed';
            }
            if ($pending) {
                $this->retry($sync, $attention ?? 'uploads_pending', 20);
                return;
            }
            if ($attention) {
                $this->attention($sync, $attention);
                return;
            }
            $sync->update(['state' => 'synced', 'next_attempt_at' => null, 'last_error' => null, 'attempts' => 0]);
        });
        foreach ($uploads as $fingerprint) {
            DeliverStaffFormAttachment::dispatch($sync->kind, $sync->request_id, $fingerprint)->afterCommit();
        }
    }

    private function retry(StaffFormAttachmentSync $sync, string $reason, int $limit = 5): void
    {
        $attempts = $sync->attempts + 1;
        if ($attempts >= $limit) {
            $this->attention($sync, $reason);
            return;
        }
        $sync->update(['attempts' => $attempts, 'last_error' => $reason, 'next_attempt_at' => now()->addMinute()]);
    }

    private function attention(StaffFormAttachmentSync $sync, string $reason): void
    {
        $sync->update(['state' => 'attention', 'last_error' => $reason, 'next_attempt_at' => null]);
    }
}
