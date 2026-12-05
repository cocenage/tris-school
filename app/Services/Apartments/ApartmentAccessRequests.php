<?php

namespace App\Services\Apartments;

use App\Models\Apartment;
use App\Models\ApartmentAccessRequest;
use App\Models\ApartmentUserAccess;
use App\Models\User;
use App\Services\MobilePush\RequestNotification;
use App\Services\RolePreviewContext;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOutboundMonitor;
use App\Models\TelegramOutboundOperation;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ApartmentAccessRequests
{
    public function __construct(private ApartmentAccessService $access) {}

    public static function available(): bool
    {
        return Schema::hasTable('apartment_access_requests');
    }

    public function canRequest(?User $user): bool
    {
        return $user?->isApproved() && in_array($user->role, ['cleaner', 'supervisor'], true)
            && ! $this->access->canManage($user) && ! app(RolePreviewContext::class)->isActive();
    }

    public function canReview(?User $user): bool
    {
        return $user?->isApproved() && $user->isAdmin() && $this->access->canManage($user)
            && ! app(RolePreviewContext::class)->isActive();
    }

    public function catalog(User $user): Builder
    {
        abort_unless($user->isApproved() && ! app(RolePreviewContext::class)->isActive(), 403);

        if (! self::available() || ! $this->canRequest($user)) {
            return $this->access->visibleQuery($user)
                ->when(! $user->isAdmin(), fn (Builder $q) => $q->where('information_status', 'published'));
        }

        return Apartment::query()->where('is_active', true)->where('information_status', 'published');
    }

    public function submit(User $actor, int $apartmentId, string $reason = ''): ApartmentAccessRequest
    {
        abort_unless($this->canRequest($actor), 403);
        $reason = trim($reason);
        if (mb_strlen($reason) > 600) {
            throw ValidationException::withMessages(['reason' => 'Комментарий должен содержать не более 600 символов.']);
        }
        $created = false;
        $record = DB::transaction(function () use ($actor, $apartmentId, $reason, &$created) {
            $apartment = Apartment::query()->whereKey($apartmentId)->where('is_active', true)
                ->where('information_status', 'published')->lockForUpdate()->firstOrFail();
            $current = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($this->canRequest($current), 403);
            if ($this->access->canView($current, $apartment)) {
                throw ValidationException::withMessages(['reason' => 'У вас уже есть доступ к этой квартире.']);
            }
            $key = $current->id.':'.$apartment->id;
            $existing = ApartmentAccessRequest::query()->where('pending_key', $key)->first();
            if ($existing) {
                return $existing;
            }
            $created = true;
            return ApartmentAccessRequest::create([
                'apartment_id' => $apartment->id, 'user_id' => $current->id,
                'apartment_name' => $apartment->name, 'status' => 'pending',
                'pending_key' => $key, 'comment' => $reason,
            ]);
        });
        if ($created) {
            try {
                $this->notifyReviewers($record->load('user'));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        return $record;
    }

    public function decide(User $actor, int $id, string $decision, ?string $comment = null, bool $syncTelegram = true): ApartmentAccessRequest
    {
        abort_unless($this->canReview($actor), 403);
        abort_unless(in_array($decision, ['today', 'week', 'forever', 'reject'], true), 422);
        $comment = trim((string) $comment);
        abort_if(mb_strlen($comment) > 600, 422);
        $changed = false;
        $record = DB::transaction(function () use ($actor, $id, $decision, $comment, &$changed) {
            $record = ApartmentAccessRequest::query()->findOrFail($id);
            // Match submission lock order: apartment, user, then request.
            $apartment = Apartment::query()->lockForUpdate()->findOrFail($record->apartment_id);
            $user = User::query()->lockForUpdate()->findOrFail($record->user_id);
            $record = ApartmentAccessRequest::query()->lockForUpdate()->findOrFail($id);
            if ($record->status !== 'pending') {
                return $record;
            }
            abort_unless($this->canReview($actor->fresh()), 403);
            $expires = match ($decision) {
                'today' => now('Europe/Rome')->endOfDay(),
                'week' => now('Europe/Rome')->addDays(7),
                default => null,
            };
            if ($decision !== 'reject') {
                abort_unless($user->isApproved() && $apartment->is_active && $apartment->information_status === 'published', 409, 'Квартира или сотрудник больше недоступны.');
                $grant = ApartmentUserAccess::query()->where('apartment_id', $apartment->id)->where('user_id', $user->id)->lockForUpdate()->first();
                // Never shorten an existing active grant through a pending request.
                if ($grant?->isActive() && ($grant->expires_at === null || ($expires && $grant->expires_at->gte($expires)))) {
                    $expires = $grant->expires_at;
                } else {
                    $this->access->grant($actor, $apartment, $user, $expires);
                }
            }
            $record->update([
                'status' => $decision === 'reject' ? 'rejected' : 'approved',
                'pending_key' => null, 'reviewed_by' => $actor->id, 'answered_at' => now(),
                'answer_seen_at' => null, 'expires_at' => $decision === 'reject' ? null : $expires,
                'admin_comment' => $comment !== '' ? $comment : null,
            ]);
            $changed = true;
            return $record;
        });
        if ($changed) {
            if ($syncTelegram) {
                try {
                    $this->syncReviewMessage($record);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
            try {
                $this->notifyEmployee($record->load('user'));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        return $record;
    }

    private function notifyReviewers(ApartmentAccessRequest $record): void
    {
        $chat = (string) config('services.telegram.apartment_access_chat_id');
        $thread = (string) config('services.telegram.apartment_access_thread_id');
        $context = [
            'operation_key' => 'apartment_access:created:'.$record->id,
            'notification_type' => 'apartment_access',
            'bot' => 'work',
            'source_type' => 'ApartmentAccessRequest',
            'source_id' => $record->id,
            'chat_id' => $chat !== '' ? $chat : null,
            'message_thread_id' => $thread !== '' ? $thread : null,
        ];
        $monitor = app(TelegramOutboundMonitor::class);
        $monitor->expect($context);
        if ($chat === '' || ! config('services.telegram.bot_token')) {
            Log::warning('Apartment access Telegram destination is not configured.', ['request_id' => $record->id]);
            return;
        }
        if (Schema::hasTable('telegram_outbound_operations') && ! $monitor->reserveExpected($context)) {
            return;
        }
        $buttons = [];
        foreach (['today' => 'На сегодня', 'week' => 'На неделю', 'forever' => 'Бессрочно', 'reject' => 'Отказать'] as $action => $label) {
            $buttons[] = ['text' => $label, 'callback_data' => 'aptaccess:'.$action.':'.$record->id];
        }
        $keyboard = [array_slice($buttons, 0, 2), array_slice($buttons, 2, 2)];
        $keyboard[] = [['text' => 'Открыть админку', 'url' => (\Illuminate\Support\Facades\Route::has('filament.admin.resources.apartment-access-requests.index') ? route('filament.admin.resources.apartment-access-requests.index') : url('/admin/apartment-access-requests'))]];
        $id = $monitor->withContext($context, fn () => app(TelegramBotService::class)->sendMessage(
            $chat, $this->reviewText($record), $thread !== '' ? $thread : null,
            replyMarkup: ['inline_keyboard' => $keyboard],
        ));
        if (! $id) {
            Log::warning('Apartment access Telegram delivery is not confirmed.', ['request_id' => $record->id]);
        }
    }

    private function reviewText(ApartmentAccessRequest $record): string
    {
        $record->loadMissing('user');
        $status = match ($record->status) {
            'approved' => 'Доступ одобрен'.($record->expires_at ? ' до '.$record->expires_at->copy()->timezone('Europe/Rome')->format('d.m.Y H:i') : ' бессрочно'),
            'rejected' => 'Отказано',
            default => 'На рассмотрении',
        };

        return implode("\n", [
            '<b>Запрос доступа к квартире #'.$record->id.'</b>',
            '',
            '<b>Сотрудник:</b> '.e($record->user?->name ?? '—'),
            '<b>Квартира:</b> '.e($record->apartment_name),
            ...($record->comment !== '' && $record->comment !== null ? ['<b>Причина:</b> '.e($record->comment)] : []),
            '',
            '<b>'.e($status).'</b>',
            ...($record->admin_comment ? ['Комментарий: '.e($record->admin_comment)] : []),
        ]);
    }

    private function syncReviewMessage(ApartmentAccessRequest $record): void
    {
        if (! Schema::hasTable('telegram_outbound_operations') || ! config('services.telegram.bot_token')) {
            return;
        }
        $source = TelegramOutboundOperation::query()
            ->where('operation_key', 'apartment_access:created:'.$record->id)
            ->where('status', 'sent')->first();
        if (! $source?->telegram_message_id || ! $source->chat_id) {
            return;
        }
        app(TelegramOutboundMonitor::class)->withContext([
            'operation_key' => 'apartment_access:reviewed:'.$record->id,
            'notification_type' => 'apartment_access',
            'source_type' => 'ApartmentAccessRequest',
            'source_id' => $record->id,
        ], fn () => app(TelegramBotService::class)->editMessage(
            (string) $source->chat_id, (string) $source->telegram_message_id, [],
            $this->reviewText($record), replyMarkup: ['inline_keyboard' => []], forceLegacy: true,
        ));
    }

    private function notifyEmployee(ApartmentAccessRequest $record): void
    {
        $sent = app(RequestNotification::class)->deliver($record->user_id, 'apartment_access', $record->id, $record->status, 'apartment_access:'.$record->id.':'.$record->status);
        if (! $sent && $record->user?->isApproved() && $record->user->telegram_id && config('services.telegram.bot_token')) {
            app(TelegramBotService::class)->sendMessage((string) $record->user->telegram_id,
                'Заявка на доступ к квартире рассмотрена. '.($record->status === 'approved' ? 'Доступ предоставлен.' : 'В доступе отказано.'),
                replyMarkup: ['inline_keyboard' => [[['text' => 'Открыть заявку', 'url' => route('page-applications', ['request' => 'apartment_access:'.$record->id])]]]]);
        }
    }
}
