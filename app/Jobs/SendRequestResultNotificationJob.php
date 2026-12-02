<?php

namespace App\Jobs;

use App\Services\Telegram\TelegramOutboundMonitor;
use App\Services\MobilePush\RequestNotification;
use App\Services\Forms\RequestLifecycle;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendRequestResultNotificationJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 30;
    public int $uniqueFor = 3600;

    public ?array $deliveryContext = null;

    public function backoff(): array
    {
        return [10, 30];
    }

    public function __construct(
        public string $serviceClass,
        public string $modelClass,
        public int $modelId,
        public bool $markNotified = false,
    ) {
        // The job is constructed before it is queued; this reservation survives a lost queue dispatch.
        try {
            $record = $modelClass::query()->with('user')->find($modelId);
            $this->deliveryContext = $record ? self::reserve($record) : null;
        } catch (Throwable) {
            // Delivery monitoring must not prevent a business notification from entering the queue.
            $this->deliveryContext = null;
        }
    }

    public static function reserve(Model $record): ?array
    {
        try {
            $record->loadMissing('user');
            $chatId = $record->user?->telegram_id;
            if (! $chatId || ! config('services.telegram.bot_token')) {
                return null;
            }

            $details = method_exists($record, 'days') ? $record->days()->pluck('status', 'id')->all()
                : (method_exists($record, 'lines') ? $record->lines()->pluck('status', 'id')->all() : []);
            $version = substr(hash('sha256', json_encode([$record->status, $record->updated_at?->toISOString(), $details])), 0, 16);
            $type = match (class_basename($record)) {
                'DayOffRequest' => 'day_off', 'VacationRequest' => 'vacation', 'InventoryRequest' => 'inventory',
                default => 'other',
            };
            $context = [
                'operation_key' => $type.':result:'.$record->getKey().':'.$version,
                'notification_type' => $type, 'bot' => 'work', 'chat_id' => (string) $chatId,
                'source_type' => class_basename($record), 'source_id' => $record->getKey(),
            ];
            app(TelegramOutboundMonitor::class)->expect($context);

            return $context;
        } catch (Throwable) {
            return null;
        }
    }

    public function uniqueId(): string
    {
        return $this->serviceClass . ':' . $this->modelClass . ':' . $this->modelId;
    }

    public function handle(): void
    {
        $record = ($this->modelClass)::query()->find($this->modelId);

        if (! $record) {
            Log::warning('Telegram result job skipped: record not found', [
                'model' => $this->modelClass,
                'record_id' => $this->modelId,
            ]);

            return;
        }

        if ($record->telegram_review_version !== null) {
            return; // The structured decision outbox owns this notification.
        }

        // In the isolated DEV environment there is no Telegram destination.
        // Reuse the final-result job for older structured request paths as well.
        $pushAccepted = false;
        if (! $this->deliveryContext && RequestNotification::enabled()) {
            $kind = match (class_basename($record)) {
                'DayOffRequest' => 'day_off', 'VacationRequest' => 'vacation',
                'InventoryRequest' => 'inventory', default => null,
            };
            if ($kind !== null && app(RequestLifecycle::class)->describe($record, $kind)['completed']) {
                $rows = $kind === 'inventory' ? $record->lines : $record->days;
                $revision = hash('sha256', json_encode([
                    $record->status, $record->admin_comment,
                    $rows->sortBy('id')->map(fn ($row) => [
                        $row->id, $row->status, $row->admin_comment,
                        $row->reviewed_at, $row->processed_at, $row->issued_qty, $row->approved_qty,
                    ])->values()->all(),
                ], JSON_THROW_ON_ERROR));
                $pushAccepted = app(RequestNotification::class)->deliver(
                    (int) $record->user_id, $kind, (int) $record->id, $record->status,
                    'legacy:'.$kind.':'.$record->id.':'.$revision,
                );
            }
        }
        if ($pushAccepted) {
            // FCM accepted; do not send the same result to the fallback channel.
        } elseif ($this->deliveryContext) {
            app(TelegramOutboundMonitor::class)->withContext(
                $this->deliveryContext,
                fn () => app($this->serviceClass)->sendResult($record),
            );
        } else {
            app($this->serviceClass)->sendResult($record);
        }

        if ($this->markNotified && in_array('notified_at', $record->getFillable(), true)) {
            $record->forceFill(['notified_at' => now()])->saveQuietly();
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Telegram result notification job failed permanently', [
            'service' => $this->serviceClass,
            'model' => $this->modelClass,
            'record_id' => $this->modelId,
            'exception' => class_basename($exception),
        ]);
    }
}
