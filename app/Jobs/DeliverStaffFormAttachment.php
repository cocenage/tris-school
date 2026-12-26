<?php

namespace App\Jobs;

use App\Models\FeedbackSuggestion;
use App\Models\SalaryQuestion;
use App\Models\ScheduleQuestion;
use App\Models\TelegramOutboundOperation;
use App\Services\Forms\StaffFormAttachmentSyncService;
use App\Services\Telegram\TelegramOutboundMonitor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** One durable operation per file. Never repeat an ambiguous upload. */
class DeliverStaffFormAttachment implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 40;
    public int $uniqueFor = 600;

    public function __construct(public string $kind, public int $recordId, public string $fingerprint) {}

    public static function fingerprint(array $file): string
    {
        return hash('sha256', json_encode([$file['path'] ?? '', $file['name'] ?? '', $file['mime'] ?? '', $file['size'] ?? 0], JSON_THROW_ON_ERROR));
    }

    public function uniqueId(): string
    {
        return $this->kind.':'.$this->recordId.':'.$this->fingerprint;
    }

    public function handle(TelegramOutboundMonitor $monitor): void
    {
        \Illuminate\Support\Facades\Cache::lock(
            \App\Services\Forms\StaffFormAttachmentSyncService::lockKey($this->kind, $this->recordId), 120
        )->block(5, fn () => $this->deliver($monitor));
    }

    private function deliver(TelegramOutboundMonitor $monitor): void
    {
        $model = match ($this->kind) {
            'salary' => SalaryQuestion::class,
            'schedule' => ScheduleQuestion::class,
            'feedback' => FeedbackSuggestion::class,
            default => null,
        };
        $record = $model ? $model::query()->find($this->recordId) : null;
        if (! $record || ! $record->telegram_source_message_id
            || (string) $record->telegram_source_chat_id !== StaffFormAttachmentSyncService::chatId($this->kind)
            || (string) $record->telegram_source_thread_id !== (string) config('services.staff_forms.'.$this->kind.'_thread_id')) {
            return;
        }
        $file = collect($record->attachments ?? [])->first(fn ($file) => self::fingerprint($file) === $this->fingerprint);
        $path = (string) ($file['path'] ?? '');
        $key = 'staff-attachment:'.$this->uniqueId();
        $previous = TelegramOutboundOperation::query()->where('operation_key', $key)->first();
        if ($previous && ($previous->status !== 'expected' || $previous->attempts >= 3
            || ($previous->scheduled_for && $previous->scheduled_for->isFuture()))) {
            return;
        }
        if (! $file || ! str_starts_with($path, 'staff-forms/'.$this->kind.'/')
            || str_contains($path, '..') || str_contains($path, '\\') || ! Storage::disk('public')->exists($path)) {
            return;
        }
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            return;
        }
        $mime = (string) ($file['mime'] ?? '');
        // Telegram photo/video endpoints have narrower format limits than generic files.
        [$method, $field] = match (true) {
            in_array($mime, ['image/jpeg', 'image/png'], true) => ['sendPhoto', 'photo'],
            $mime === 'video/mp4' => ['sendVideo', 'video'],
            default => ['sendDocument', 'document'],
        };
        $stream = Storage::disk('public')->readStream($path);
        if (! is_resource($stream)) {
            return;
        }
        $context = [
            'operation_key' => $key, 'notification_type' => 'staff_form_attachment',
            'method' => $method, 'bot' => 'work',
            'source_type' => class_basename($record), 'source_id' => $record->id,
            'chat_id' => (string) $record->telegram_source_chat_id,
            'message_thread_id' => (string) $record->telegram_source_thread_id,
        ];
        try {
            if (! $monitor->reserveExpected($context)) {
                return;
            }
            $name = basename(str_replace('\\', '/', (string) ($file['name'] ?? basename($path))));
            $response = $monitor->withContext($context, fn () => Http::withOptions([
                'force_ip_resolve' => config('services.telegram.ip_resolve', 'v6'),
            ])->connectTimeout(3)->timeout(25)->attach($field, $stream, $name)->post(
                'https://api.telegram.org/bot'.$token.'/'.$method,
                [
                    'chat_id' => (string) $record->telegram_source_chat_id,
                    'message_thread_id' => (int) $record->telegram_source_thread_id,
                    'reply_parameters' => json_encode(['message_id' => (int) $record->telegram_source_message_id, 'allow_sending_without_reply' => false], JSON_THROW_ON_ERROR),
                    'caption' => '📎 '.mb_substr($name, 0, 200),
                ],
            ));
            $id = $response->json('result.message_id');
            if ($response->successful() && $response->json('ok') === true && is_numeric($id)) {
                TelegramOutboundOperation::query()->where('operation_key', $key)->update([
                    'status' => 'sent', 'telegram_message_id' => (int) $id, 'finished_at' => now(),
                ]);
            } elseif ($response->status() === 429 || (int) $response->json('error_code') === 429) {
                // A definite rate-limit rejection did not deliver the message. Respect the server's delay.
                TelegramOutboundOperation::query()->where('operation_key', $key)->update([
                    'status' => 'expected', 'scheduled_for' => now()->addSeconds(max(60, (int) $response->json('parameters.retry_after', 60))),
                    'error_code' => 429,
                ]);
            } else {
                TelegramOutboundOperation::query()->where('operation_key', $key)->where('status', 'pending')->update([
                    'status' => 'uncertain', 'finished_at' => now(),
                ]);
                Log::warning('Staff form attachment not confirmed.', ['kind' => $this->kind, 'record_id' => $this->recordId]);
            }
        } catch (\Throwable $exception) {
            // Do not leak the bot token from HTTP exceptions or blindly retry.
            $cause = $exception->getPrevious();
            $errno = $cause instanceof \GuzzleHttp\Exception\ConnectException ? ($cause->getHandlerContext()['errno'] ?? null) : null;
            $safeRetry = $exception instanceof \Illuminate\Http\Client\ConnectionException && in_array($errno, [5, 6, 7], true);
            TelegramOutboundOperation::query()->where('operation_key', $key)->whereIn('status', ['pending', 'uncertain'])->update([
                'status' => $safeRetry ? 'expected' : 'uncertain', 'finished_at' => now(),
                'scheduled_for' => $safeRetry ? now()->addMinute() : null,
            ]);
            Log::warning('Staff form attachment delivery failed.', ['kind' => $this->kind, 'record_id' => $this->recordId, 'exception' => class_basename($exception)]);
        } finally {
            fclose($stream);
        }
    }
}
