<?php

namespace App\Services\MobilePush;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

final class RequestNotification
{
    public const KINDS = ['inventory', 'salary', 'day_off', 'vacation', 'schedule', 'feedback', 'apartment_access'];

    public function __construct(private readonly FcmTransport $transport) {}

    public static function enabled(): bool
    {
        return PushService::enabled() && (bool) config('mobile_push.request_notifications');
    }

    public static function payload(string $kind, int $id, string $status): array
    {
        $title = match ($status) {
            'ask' => 'Требуется уточнение по заявке',
            'reply' => 'Получен ответ на уточнение',
            'new', 'assigned' => 'Заявка требует рассмотрения',
            'overdue' => 'Просрочено действие по заявке',
            'in_progress' => 'Заявка в работе',
            'approved', 'partially_approved', 'issued', 'partially_issued',
            'rejected', 'cancelled', 'reviewed', 'closed' => 'Заявка рассмотрена',
            default => 'Новый ответ на заявку',
        };

        // Keep the lock screen and the FCM payload free of comments, names,
        // salary information and the actual decision.
        return [
            'title' => $title,
            'body' => 'Откройте TRIS Academy, чтобы посмотреть подробности.',
            'data' => ['kind' => 'tris_request', 'request_kind' => $kind, 'request_id' => (string) $id],
        ];
    }

    /**
     * True means at least one currently registered device was accepted by FCM.
     * It does not mean the employee received or read the message.
     * A missing/failed/ambiguous attempt leaves Telegram available.
     */
    public function deliver(int $userId, string $kind, int $requestId, string $status, string $eventKey): bool
    {
        if (in_array($kind, self::KINDS, true) && $requestId > 0) {
            \App\Services\Journal\JournalService::recordRequest($userId, $kind, $requestId, $status, $eventKey);
        }
        if (! self::enabled() || ! in_array($kind, self::KINDS, true) || $requestId < 1) {
            return false;
        }

        $accepted = false;
        try {
            if (! User::query()->activeStaff()->whereKey($userId)->exists()) {
                return false;
            }

            $devices = DB::table('mobile_push_devices')->where('user_id', $userId)
                ->whereNull('revoked_at')->where('last_seen_at', '>=', now()->subDay())->get();
            $payload = self::payload($kind, $requestId, $status);
            foreach ($devices as $device) {
                // Same decision/device/token gets the same ID on retries.
                $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'tris:request:'.$eventKey.':'.$userId.':'.$device->id.':'.$device->token_hash)->toString();
                $inserted = DB::table('mobile_push_notifications')->insertOrIgnore([
                    'id' => $id, 'user_id' => $userId, 'device_id' => $device->id,
                    'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);

                if (! $inserted) {
                    $accepted = DB::table('mobile_push_notifications')->where('id', $id)
                        ->where('status', 'accepted')->exists() || $accepted;
                    // Do not repeat an external send whose result is uncertain.
                    continue;
                }

                $current = DB::table('mobile_push_devices')->where('id', $device->id)
                    ->where('user_id', $userId)->where('token_hash', $device->token_hash)
                    ->whereNull('revoked_at')->where('last_seen_at', '>=', now()->subDay())->first();
                if (! $current || ! User::query()->activeStaff()->whereKey($userId)->exists()) {
                    DB::table('mobile_push_notifications')->where('id', $id)->update([
                        'status' => 'failed', 'error_code' => 'DEVICE_INACTIVE', 'updated_at' => now(),
                    ]);
                    continue;
                }

                try {
                    $result = $this->transport->sendNotification(Crypt::decryptString($current->token), $id, $payload);
                } catch (\Throwable) {
                    $result = ['status' => 'failed', 'error' => 'FCM_TRANSPORT_FAILED'];
                }

                DB::table('mobile_push_notifications')->where('id', $id)->update([
                    'status' => $result['status'], 'error_code' => $result['error'], 'updated_at' => now(),
                ]);

                if ($result['error'] === 'UNREGISTERED') {
                    DB::table('mobile_push_devices')->where('id', $current->id)->where('token', $current->token)
                        ->update(['revoked_at' => now(), 'updated_at' => now()]);
                }
                $accepted = $result['status'] === 'accepted' || $accepted;
            }

            return $accepted;
        } catch (\Throwable $exception) {
            Log::warning('Request push could not be attempted.', ['exception' => class_basename($exception)]);
            return $accepted;
        }
    }
}
