<?php

namespace App\Jobs;

use App\Models\StaffFormAttachmentSync;
use App\Models\TelegramOutboundOperation;
use App\Services\Forms\StaffFormAttachmentSyncService as Sync;
use App\Services\Telegram\TelegramOutboundMonitor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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

    public function handle(TelegramOutboundMonitor $monitor): void
    {
        $sync = StaffFormAttachmentSync::query()->find($this->syncId);
        if (! $sync || $sync->state !== 'pending') {
            return;
        }

        $uploads = [];
        Cache::lock(Sync::lockKey($sync->kind, $sync->request_id), 120)->block(5, function () use ($sync, $monitor, &$uploads): void {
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

            // Update the actual card, including a request that has not been decided yet.
            if ($sync->card_dirty) {
                if (! Sync::telegram($sync->kind)->syncSource($record)) {
                    $this->retry($sync, 'card_edit_failed');
                    return;
                }
                $sync->update(['card_dirty' => false, 'attempts' => 0]);
                $this->defer($sync);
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
            foreach ($receipts as $key => $receipt) {
                if ($desired->has($key) || $receipt->status === 'deleted') {
                    continue;
                }
                if ($receipt->status === 'expected' && ! $receipt->telegram_message_id) {
                    continue;
                }
                if ($receipt->status !== 'sent' || ! $receipt->telegram_message_id) {
                    $attention = 'removed_upload_unconfirmed';
                    continue;
                }
                if ((string) $receipt->chat_id !== (string) $record->telegram_source_chat_id
                    || (string) $receipt->message_thread_id !== (string) $record->telegram_source_thread_id) {
                    $attention = 'destination_changed';
                    continue;
                }
                if ((int) $receipt->telegram_message_id === (int) $record->telegram_source_message_id) {
                    $attention = 'invalid_attachment_receipt';
                    continue;
                }
                // At most one network deletion per job. Telegram may refuse older messages.
                $result = $this->remove($receipt, $monitor);
                if ($result === 'deleted') {
                    $sync->update(['attempts' => 0]);
                    $this->defer($sync);
                    return;
                }
                if ($result === 'retry') {
                    $this->retry($sync, 'delete_failed');
                    return;
                }
                $attention = 'delete_refused';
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

    private function remove(TelegramOutboundOperation $receipt, TelegramOutboundMonitor $monitor): string
    {
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            return 'retry';
        }
        $key = 'staff-attachment-delete:'.$receipt->id;
        $context = [
            'operation_key' => $key, 'notification_type' => 'staff_form_attachment_delete',
            'method' => 'deleteMessage', 'bot' => 'work',
            'source_type' => $receipt->source_type, 'source_id' => $receipt->source_id,
            'chat_id' => $receipt->chat_id, 'message_thread_id' => $receipt->message_thread_id,
        ];
        try {
            $monitor->expect($context);
            $response = $monitor->withContext($context, fn () => Http::withOptions([
                'force_ip_resolve' => config('services.telegram.ip_resolve', 'v6'),
            ])->connectTimeout(3)->timeout(20)->post('https://api.telegram.org/bot'.$token.'/deleteMessage', [
                'chat_id' => $receipt->chat_id, 'message_id' => $receipt->telegram_message_id,
            ]));
            if (($response->successful() && $response->json('ok') === true)
                || ($response->status() === 400 && str_contains(mb_strtolower((string) $response->json('description')), 'message to delete not found'))) {
                $receipt->update(['status' => 'deleted']);
                return 'deleted';
            }
            return in_array($response->status(), [400, 403, 404], true) ? 'refused' : 'retry';
        } catch (\Throwable $exception) {
            Log::warning('Staff attachment deletion not confirmed.', ['operation_id' => $receipt->id]);
            return 'retry';
        }
    }

    private function defer(StaffFormAttachmentSync $sync): void
    {
        $sync->update(['next_attempt_at' => now()->addMinute()]);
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
