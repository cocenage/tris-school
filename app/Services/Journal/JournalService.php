<?php

namespace App\Services\Journal;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class JournalService
{
    public const TYPES = ['news', 'transport', 'request', 'control', 'academy', 'celebration', 'schedule'];
    public const UPDATE_DESTINATIONS = ['page-home', 'page-home.instructions', 'page-menu', 'page-apartments', 'page-applications', 'page-checks', 'page-profile'];

    public static function recordRequest(int $userId, string $kind, int $requestId, string $status, string $eventKey): void
    {
        if (! in_array($kind, \App\Services\MobilePush\RequestNotification::KINDS, true) || $requestId < 1) {
            return;
        }
        if (! app()->environment('mobiledev', 'testing')
            && ! (\App\Services\MobilePreview::enabled() && \App\Services\MobilePreview::allowed(User::find($userId)))) {
            return;
        }

        $title = match ($status) {
            'ask' => 'Требуется уточнение по заявке',
            'reply' => 'Получен ответ на уточнение',
            'new', 'assigned' => 'Заявка требует рассмотрения',
            'overdue' => 'Просрочено действие по заявке',
            'approved', 'issued' => 'Заявка одобрена',
            'partially_approved', 'partially_issued' => 'Заявка одобрена частично',
            'rejected' => 'Заявка отклонена',
            'in_progress' => 'Заявка в работе',
            'cancelled' => 'Заявка отменена',
            default => 'Заявка рассмотрена',
        };
        $body = match ($kind) {
            'day_off' => 'Выходной',
            'vacation' => 'Отпуск',
            'inventory' => 'Инвентарь',
            'salary' => 'Вопрос по зарплате',
            'schedule' => 'Вопрос по графику',
            'feedback' => 'Обратная связь',
            'apartment_access' => 'Доступ к квартире',
            default => 'Открой заявку, чтобы посмотреть подробности.',
        };
        try {
            if (! Schema::hasTable('journal_events') || ! User::query()->activeStaff()->whereKey($userId)->exists()) {
                return;
            }
            DB::table('journal_events')->insertOrIgnore([
                'user_id' => $userId,
                'event_key' => 'request:'.hash('sha256', $userId.':'.$kind.':'.$requestId.':'.$eventKey),
                'type' => 'request',
                'title' => $title,
                'body' => $body,
                'url' => '/applications?request='.rawurlencode($kind.':'.$requestId),
                'important' => false,
                'published_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            // Journal failure must not block existing notification delivery.
            Log::warning('Journal request event could not be stored.', ['exception' => class_basename($exception)]);
        }
    }

    /** Mark only this employee's already published events for the actually opened request. */
    public static function markRequestRead(int $userId, string $kind, int $requestId, \DateTimeInterface $through): void
    {
        if (! in_array($kind, \App\Services\MobilePush\RequestNotification::KINDS, true) || $requestId < 1) return;
        try {
            if (! Schema::hasTable('journal_events') || ! Schema::hasTable('journal_reads')) return;
            $events = DB::table('journal_events')->where('user_id', $userId)->where('type', 'request')
                ->where('url', '/applications?request='.rawurlencode($kind.':'.$requestId))
                ->where('published_at', '<=', $through)->pluck('id');
            foreach ($events->chunk(100) as $ids) {
                DB::table('journal_reads')->insertOrIgnore($ids->map(fn ($id) => [
                    'journal_event_id' => $id, 'user_id' => $userId, 'read_at' => $through,
                ])->all());
            }
        } catch (\Throwable $exception) {
            Log::warning('Journal request read could not be stored.', ['exception' => class_basename($exception)]);
        }
    }

    public function publish(array $data): void
    {
        DB::table('journal_events')->insert([
            'user_id' => null,
            'event_key' => 'publication:'.Str::uuid(),
            'type' => $data['type'],
            'title' => $data['title'],
            'body' => $data['body'],
            'url' => ($data['type'] === 'academy' && in_array($data['destination'] ?? null, self::UPDATE_DESTINATIONS, true)) ? route($data['destination'], [], false) : null,
            'important' => (bool) ($data['important'] ?? false),
            'published_at' => now(),
        ]);
    }

    public function visible(int $userId)
    {
        $admin = User::query()->activeStaff()->whereKey($userId)->where('role', 'admin')->exists();
        return DB::table('journal_events')
            ->when(! $admin, fn ($query) => $query->where('journal_events.event_key', 'not like', 'ops-incident:%'))
            ->where(function ($query) use ($userId): void {
            $query->whereNull('journal_events.user_id')->orWhere('journal_events.user_id', $userId);
        })->where('journal_events.published_at', '<=', now());
    }
}
