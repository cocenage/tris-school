<?php

namespace App\Services\Telegram;

use App\Models\User;
use App\Services\MobilePush\FcmTransport;
use App\Services\MobilePush\PushService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;
use Throwable;

/** Durable admin-only journal notice and optional existing native push transport. */
class TelegramOperationsAlert
{
    public function __construct(private readonly FcmTransport $transport) {}

    public function deliver(CarbonImmutable $now): array
    {
        if (! config('services.telegram.operations_alerts_enabled', false)) {
            return ['journal' => 0, 'push_accepted' => 0, 'push_failed' => 0, 'disabled' => true];
        }
        if (! Schema::hasTable('journal_events')) {
            throw new \RuntimeException('Incident journal unavailable.');
        }

        $result = ['journal' => 0, 'push_accepted' => 0, 'push_failed' => 0, 'disabled' => false];
        $bucket = intdiv($now->timestamp, 3600);
        foreach (User::query()->activeStaff()->where('role', 'admin')->orderBy('id')->cursor() as $admin) {
            $key = 'ops-incident:'.$admin->id.':'.$bucket;
            $inserted = DB::table('journal_events')->insertOrIgnore([
                'user_id' => $admin->id,
                'event_key' => $key,
                'type' => 'academy',
                'title' => 'TRIS Status · Требуется проверка',
                'body' => 'Обнаружен операционный сбой. Проверьте центр доставки и состояние сервисов.',
                'url' => '/admin',
                'important' => true,
                'published_at' => $now,
            ]);
            if (! $inserted) {
                continue;
            }
            $result['journal']++;
            // Production remains journal-only until the separately tested native
            // push release and revocation policy are available.
            if (! PushService::enabled() || ! Schema::hasTable('mobile_push_devices')
                || ! Schema::hasTable('mobile_push_notifications')) {
                continue;
            }
            $devices = DB::table('mobile_push_devices')->where('user_id', $admin->id)
                ->whereNull('revoked_at')->where('last_seen_at', '>=', $now->subDay())->get();
            foreach ($devices as $device) {
                if (! User::query()->activeStaff()->whereKey($admin->id)->where('role', 'admin')->exists()) {
                    break;
                }
                $current = DB::table('mobile_push_devices')->where('id', $device->id)
                    ->where('user_id', $admin->id)->where('token_hash', $device->token_hash)
                    ->whereNull('revoked_at')->where('last_seen_at', '>=', $now->subDay())->first();
                if ($current === null) {
                    continue;
                }
                $id = Uuid::uuid5(Uuid::NAMESPACE_URL, $key.':'.$device->id.':'.$device->token_hash)->toString();
                if (! DB::table('mobile_push_notifications')->insertOrIgnore([
                    'id' => $id, 'user_id' => $admin->id, 'device_id' => $device->id,
                    'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
                ])) {
                    continue;
                }
                try {
                    $sent = $this->transport->sendNotification(Crypt::decryptString($current->token), $id, [
                        'title' => 'TRIS Status',
                        'body' => 'Требуется проверка. Откройте Академию.',
                        'data' => ['kind' => 'tris_operations'],
                    ]);
                } catch (Throwable) {
                    $sent = ['status' => 'failed', 'error' => 'FCM_TRANSPORT_FAILED'];
                }
                DB::table('mobile_push_notifications')->where('id', $id)->update([
                    'status' => $sent['status'], 'error_code' => $sent['error'], 'updated_at' => now(),
                ]);
                if ($sent['error'] === 'UNREGISTERED') {
                    DB::table('mobile_push_devices')->where('id', $current->id)->where('token_hash', $current->token_hash)
                        ->update(['revoked_at' => now(), 'updated_at' => now()]);
                }
                $result[$sent['status'] === 'accepted' ? 'push_accepted' : 'push_failed']++;
            }
        }

        return $result;
    }
}
