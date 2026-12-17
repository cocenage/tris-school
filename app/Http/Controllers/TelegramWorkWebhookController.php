<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessTelegramAssistantMessage;
use App\Jobs\ProcessTelegramOperationalMessage;
use App\Jobs\RefreshTelegramWorkControlMessage;
use App\Models\DayOffRequest;
use App\Models\DayOffRequestDay;
use App\Models\TelegramScheduledMessageDelivery;
use App\Models\User;
use App\Services\Telegram\AntigocciaCommandHandler;
use App\Services\Telegram\HtmlBubbles\TelegramWidgetQueryHandler;
use App\Services\Telegram\ScheduledControlTypes;
use App\Services\Telegram\TelegramAssistantService;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOksShiftAssignmentService;
use App\Services\Telegram\TelegramDistrictRouteRegistry;
use App\Services\Telegram\TelegramOksControlCards;
use App\Services\Telegram\TelegramOperationalEventObserver;
use App\Services\Telegram\TelegramOutboundMonitor;
use App\Services\Telegram\TelegramRichMessageBuilder;
use App\Services\Telegram\TelegramScheduledControlResponseService;
use App\Services\Telegram\TelegramScheduledControlSummaryFormatter;
use App\Services\Telegram\TelegramScheduledMessageDeliveryService;
use App\Services\Telegram\TelegramShiftOpening;
use App\Services\Telegram\TelegramUpdateIngestService;
use App\Services\Telegram\TelegramWorkActionFreshness;
use App\Services\Telegram\TelegramWorkCallbackFeedback;
use App\Services\Telegram\TelegramWorkControlMessageSync;
use App\Services\TelegramUserNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramWorkWebhookController extends Controller
{
    private ?int $callbackStartedAt = null;

    public function __invoke(
        Request $request,
        string $secret,
        TelegramUpdateIngestService $ingestService,
        TelegramAssistantService $assistantService,
        TelegramScheduledControlResponseService $responses,
        TelegramDistrictRouteRegistry $districts,
    ) {
        if ($secret !== config('services.telegram.work_webhook_secret')) {
            abort(403);
        }

        return $this->processUpdate(
            $request->all(),
            $ingestService,
            $assistantService,
            $responses,
            $districts,
        );
    }

    public function processUpdate(
        array $update,
        TelegramUpdateIngestService $ingestService,
        TelegramAssistantService $assistantService,
        TelegramScheduledControlResponseService $responses,
        TelegramDistrictRouteRegistry $districts,
        bool $dispatchAssistantAfterResponse = true,
    ) {
        $actionFreshness = app(TelegramWorkActionFreshness::class);
        $updateType = match (true) {
            isset($update['callback_query']) => 'callback_query',
            isset($update['widget_query']) => 'widget_query',
            isset($update['inline_query']) => 'inline_query',
            isset($update['message']) => 'message',
            isset($update['edited_message']) => 'edited_message',
            isset($update['channel_post']) => 'channel_post',
            default => 'unknown',
        };

        Log::debug('Telegram work webhook received', [
            'update_id' => is_numeric($update['update_id'] ?? null) ? (int) $update['update_id'] : null,
            'update_type' => $updateType,
            'has_callback_query' => $updateType === 'callback_query',
            'has_widget_query' => $updateType === 'widget_query',
        ]);

        if (isset($update['inline_query'])) {
            try {
                return app(AntigocciaCommandHandler::class)->handleInline($update['inline_query']);
            } catch (\Throwable $e) {
                Log::error('Telegram inline query failed.', ['exception' => class_basename($e)]);

                return response()->json(['ok' => false], 500);
            }
        }

        if (isset($update['widget_query'])) {
            if (! (bool) config('services.telegram.htmlbubbles.enabled', false)) {
                return response()->json(['ok' => true, 'skipped' => 'htmlbubbles_disabled']);
            }

            return app(TelegramWidgetQueryHandler::class)
                ->handle($update['widget_query']);
        }

        if (isset($update['callback_query'])) {
            if ($actionFreshness->callbackRequiresReconciliation()) {
                // Even a discarded stale callback needs acknowledgement, or Telegram spins indefinitely.
                $this->answerCallback($update['callback_query'], '⌛ Действие устарело. Проверьте статус в Academy.');
                $actionFreshness->recordManualReconciliation($update, 'callback_backlog_guard');

                return response()->json(['ok' => true, 'skipped' => 'manual_reconciliation_required']);
            }

            return $this->handleCallbackQuery($update['callback_query']);
        }

        $message = $update['message']
            ?? $update['edited_message']
            ?? $update['channel_post']
            ?? null;

        if (! $message) {
            return response()->json(['ok' => true, 'skipped' => 'no_message']);
        }

        // ANTIGOCCIA is available in private chats and every group/topic where this bot receives commands.
        // Do not pass this command through the private-message fallback or assistant pipeline.
        if (isset($update['message']) && app(AntigocciaCommandHandler::class)->isCommand($message)) {
            if (! $actionFreshness->messageIsCurrent($message)) {
                return response()->json(['ok' => true, 'skipped' => 'stale_antigoccia_command']);
            }

            try {
                return app(AntigocciaCommandHandler::class)->handle($message);
            } catch (\Throwable $e) {
                Log::error('ANTIGOCCIA command reply failed', ['exception' => class_basename($e)]);
                return response()->json(['ok' => false], 500);
            }
        }

        if (($message['chat']['type'] ?? null) === 'private') {
            try {
                if (! $actionFreshness->messageIsCurrent($message)) {
                    $ingestService->ingest($update);
                    $actionFreshness->recordManualReconciliation($update, 'stale_private_message');

                    return response()->json(['ok' => true, 'skipped' => 'manual_reconciliation_required']);
                }

                $this->sendPrivateFallbackMessageStrict($message);

                return response()->json([
                    'ok' => true,
                    'skipped' => 'private_message',
                ]);
            } catch (\Throwable $e) {
                Log::error('Telegram private message fallback failed', [
                    'exception' => class_basename($e),
                ]);

                return response()->json(['ok' => false], 500);
            }
        }

        $shiftReply = app(TelegramOksShiftAssignmentService::class)->handleTextReply($message);
        if ($shiftReply !== null) {
            return response()->json(['ok' => true, 'shift_assignment_status' => $shiftReply]);
        }

        $chatId = (string) data_get($message, 'chat.id');

        $allowedChatIds = config('services.telegram.work_allowed_chat_ids', []);
        $isWorkAllowed = in_array($chatId, $allowedChatIds, true);
        $isOperationalChat = $districts->isOperationalChatId($chatId)
            && in_array(data_get($message, 'chat.type'), ['group', 'supergroup', 'channel'], true);
        $isControlDestination = ! $isWorkAllowed && $responses->isSupportedControlDestination($message);

        if (! $isWorkAllowed && ! $isOperationalChat && ! $isControlDestination) {
            return response()->json([
                'ok' => true,
                'skipped' => 'chat_not_allowed',
                'chat_id' => $chatId,
            ]);
        }

        try {
            $currentForActions = $actionFreshness->messageIsCurrent($message);
            $activated = $isWorkAllowed && $assistantService->isActivated($message);
            $savedMessage = $ingestService->ingest($update, $currentForActions && $activated && $this->isInstructionCommand($message));

            if ($savedMessage && ! $currentForActions && $activated) {
                $actionFreshness->recordManualReconciliation($update, 'stale_assistant_message');
            }

            if ($savedMessage) {
                if ($isControlDestination || $isWorkAllowed) {
                    $controlResponse = $responses->capture($savedMessage, $message);
                    if ($controlResponse?->delivery?->bot_type === 'work') {
                        $controlDelivery = $controlResponse->delivery;
                        if ($controlDelivery->control_type === ScheduledControlTypes::CLOSING_CLEANINGS
                            && $responses->allDistrictsConfirmed($controlDelivery)
                            && ! app(TelegramScheduledMessageDeliveryService::class)->queueClosingPayments($controlDelivery)) {
                            Log::warning('Scheduled control payment follow-up could not be queued.', ['delivery_id' => $controlDelivery->id]);
                        }
                        $this->syncWorkControlMessage($controlDelivery);
                    }
                }
            }

            if ($savedMessage && ($isOperationalChat || $isWorkAllowed) && config('services.telegram.operational_observer_enabled', false)
                && ($savedMessage->raw === null
                    || ! app(TelegramOperationalEventObserver::class)->hasCompletedCurrentRevision($savedMessage, 'work'))) {
                ProcessTelegramOperationalMessage::dispatch($savedMessage->id, 'message', 'work');
            }

            if ($savedMessage && $isWorkAllowed && $activated && $currentForActions) {
                try {
                    if ($dispatchAssistantAfterResponse) {
                        ProcessTelegramAssistantMessage::dispatchAfterResponse($savedMessage->id);
                    } else {
                        ProcessTelegramAssistantMessage::dispatch($savedMessage->id);
                    }
                } catch (\Throwable $e) {
                    Log::error('Telegram assistant processing could not be scheduled after ingest', [
                        'message_id' => $savedMessage->id,
                        'exception' => class_basename($e),
                    ]);

                    if (! $dispatchAssistantAfterResponse) {
                        throw $e;
                    }
                }
            }

            return response()->json([
                'ok' => true,
                'message_id' => $savedMessage?->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('Telegram work webhook failed', [
                'exception' => class_basename($e),
            ]);

            return response()->json(['ok' => false], 500);
        }
    }

    private function isInstructionCommand(array $message): bool
    {
        return preg_match(
            '/^\/(?:help|assistant)(?:@[^\s]+)?\b/ui',
            trim((string) ($message['text'] ?? '')),
        ) === 1;
    }

    private function handleCallbackQuery(array $callbackQuery)
    {
        $data = is_string($callbackQuery['data'] ?? null) ? $callbackQuery['data'] : '';
        $this->callbackStartedAt = hrtime(true);

        $parts = explode(':', $data, 3);
        Log::info('Telegram callback received', [
            'callback_received' => true,
            'callback_type' => $parts[0] ?? 'unknown',
            'callback_action' => $parts[1] ?? 'unknown',
        ]);

        try {
            if (str_starts_with($data, 'aptaccess:')) {
                return $this->handleApartmentAccessCallback($callbackQuery);
            }

            if (str_starts_with($data, 'access:')) {
                return $this->handleAccessCallback($callbackQuery);
            }

            if (str_starts_with($data, 'dayoffday:')) {
                return $this->handleDayOffDayCallback($callbackQuery);
            }

            if (str_starts_with($data, 'oksc:')) {
                $feedback = app(TelegramOksControlCards::class)->callback($callbackQuery);
                $this->answerCallback($callbackQuery, $feedback, showAlert: ! in_array($feedback, [
                    'Ответ сохранён. Сводка обновлена.',
                    'Ответ сохранён. Сводка обновится автоматически; повторно отвечать не нужно.',
                    'Карточка обновлена. Нажми кнопку отрицательного ответа ещё раз.',
                ], true));

                return response()->json(['ok' => true]);
            }

            if (str_starts_with($data, 'oks:')) {
                $this->answerCallback($callbackQuery, app(TelegramShiftOpening::class)->answer($callbackQuery, app(TelegramBotService::class)));

                return response()->json(['ok' => true]);
            }
            if (str_starts_with($data, 'oks1:')) {
                $result = app(TelegramOksShiftAssignmentService::class)->handleCallback($callbackQuery);
                $this->answerCallback($callbackQuery, match ($result) {
                    'assigned', 'updated' => 'Сохранено.',
                    'picker' => 'Выберите сотрудника.',
                    'unchanged' => 'Назначение уже актуально.',
                    'duplicate' => 'Это нажатие уже обработано.',
                    'stale' => 'Кнопка устарела. Сообщение обновлено.',
                    'forbidden' => 'Назначать может только администратор.',
                    'disabled' => 'Назначения ОКС пока отключены.',
                    'invalid_candidate' => 'Сотрудник больше недоступен для назначения.',
                    default => 'Действие не выполнено.',
                });

                return response()->json(['ok' => true, 'shift_assignment_status' => $result]);
            }

            if (str_starts_with($data, 'sc:') || str_starts_with($data, 'scf:')) {
                return $this->handleScheduledControlCallback($callbackQuery);
            }
        } catch (\Throwable $e) {
            $this->answerCallback($callbackQuery, 'Не удалось обработать действие. Попробуйте ещё раз.', showAlert: str_starts_with($data, 'oksc:'));
            Log::error('Telegram callback handler failed', [
                'callback_received' => true,
                'callback_type' => $parts[0] ?? 'unknown',
                'callback_action' => $parts[1] ?? 'unknown',
                'callback_target_id' => is_numeric($parts[2] ?? null) ? (int) $parts[2] : null,
                'telegram_user_found' => null,
                'application_found' => null,
                'authorization_passed' => null,
                'handler_result' => 'error',
                'exception' => class_basename($e),
                'duration_ms' => round((hrtime(true) - $this->callbackStartedAt) / 1_000_000, 2),
            ]);

            return response()->json(['ok' => true, 'handled' => false]);
        } finally {
            $this->callbackStartedAt = null;
        }

        $this->logCallbackEvent($data, null, null, null, 'unknown_callback');
        $this->answerCallback($callbackQuery, 'Это действие больше недоступно.');

        return response()->json([
            'ok' => true,
            'skipped' => 'unknown_callback',
        ]);
    }

    private function handleScheduledControlCallback(array $callbackQuery)
    {
        $data = (string) ($callbackQuery['data'] ?? '');
        $districtCallback = preg_match('/^sc:(\d+):(?:lambrate|lodi|certosa|navigli|como):(yes|no)$/', $data, $matches) === 1;
        $followupCallback = preg_match('/^scf:\d+:(yes|no)$/', $data) === 1;
        if ((! $districtCallback && ! $followupCallback)
            || ($districtCallback && ! TelegramScheduledMessageDelivery::query()->whereKey((int) $matches[1])->where('bot_type', 'work')->exists())) {
            $this->answerCallback($callbackQuery, 'Эта кнопка больше не действует.');

            return response()->json(['ok' => true, 'skipped' => 'unknown_control_callback']);
        }

        $result = app(TelegramScheduledControlResponseService::class)->captureCallback($callbackQuery);
        $delivery = $result['delivery'];
        if ($delivery === null || $result['response'] === null) {
            $this->answerCallback($callbackQuery, 'Эта кнопка больше не действует.');

            return response()->json(['ok' => true, 'callback_status' => $result['status']]);
        }

        if (ScheduledControlTypes::triggersClosingPayments((string) $delivery->control_type)
            && app(TelegramScheduledControlResponseService::class)->allDistrictsConfirmed($delivery)
            && ! app(TelegramScheduledMessageDeliveryService::class)->queueClosingPayments($delivery)) {
            Log::warning('Scheduled control payment follow-up could not be queued.', ['delivery_id' => $delivery->id]);
        }

        $refreshScheduled = $this->refreshWorkControlAfterCallback($delivery);
        $this->answerCallback($callbackQuery, $refreshScheduled ? 'Ответ сохранён.' : 'Ответ сохранён; сообщение пока не обновилось.');

        return response()->json(['ok' => true, 'callback_status' => $result['status']]);
    }

    private function refreshWorkControlAfterCallback(TelegramScheduledMessageDelivery $delivery): bool
    {
        if (config('services.telegram.work_fast_callbacks_enabled', true)
            && config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
            try {
                RefreshTelegramWorkControlMessage::dispatch((int) $delivery->id);

                return true;
            } catch (\Throwable $exception) {
                Log::warning('Work callback saved but message refresh could not be queued.', [
                    'delivery_id' => $delivery->id,
                    'exception' => class_basename($exception),
                ]);

                return false;
            }
        }

        return $this->syncWorkControlMessage($delivery);
    }

    private function syncWorkControlMessage(TelegramScheduledMessageDelivery $delivery): bool
    {
        return app(TelegramWorkControlMessageSync::class)->sync($delivery);
    }

    private function handleApartmentAccessCallback(array $callbackQuery)
    {
        $data = (string) ($callbackQuery['data'] ?? '');
        $chat = (string) data_get($callbackQuery, 'message.chat.id');
        $expected = (string) config('services.telegram.apartment_access_chat_id');
        $thread = (string) config('services.telegram.apartment_access_thread_id');
        $actorId = data_get($callbackQuery, 'from.id');
        $actor = $actorId ? User::query()->where('telegram_id', (string) $actorId)->first() : null;
        $service = app(\App\Services\Apartments\ApartmentAccessRequests::class);
        if ($expected === '' || $chat !== $expected || ($thread !== '' && (string) data_get($callbackQuery, 'message.message_thread_id') !== $thread)
            || ! $service->canReview($actor) || ! preg_match('/^aptaccess:(today|week|forever|reject):([1-9][0-9]{0,17})$/D', $data, $matches)) {
            $this->answerCallback($callbackQuery, 'Недостаточно прав или кнопка недействительна.');
            return response()->json(['ok' => true]);
        }

        $record = $service->decide($actor, (int) $matches[2], $matches[1], syncTelegram: false);
        $label = $record->status === 'approved' ? 'Доступ одобрен' : 'Отказано';
        $this->answerCallback($callbackQuery, $label);
        try {
            app(TelegramBotService::class)->editMessage($chat, (string) data_get($callbackQuery, 'message.message_id'), [],
                '<b>Запрос доступа к квартире #'.$record->id.'</b>'."\n".e($record->user?->name ?? '—')."\n".e($record->apartment_name)."\n".e($record->comment)."\n".e($label.($record->status === 'approved' ? ($record->expires_at ? ' до '.$record->expires_at->copy()->timezone('Europe/Rome')->format('d.m.Y H:i') : ' бессрочно') : '')),
                replyMarkup: ['inline_keyboard' => []], forceLegacy: true);
        } catch (\Throwable $exception) {
            report($exception);
        }
        return response()->json(['ok' => true]);
    }

    private function handleAccessCallback(array $callbackQuery)
    {
        $data = $callbackQuery['data'] ?? '';
        $parts = explode(':', $data);

        if (count($parts) !== 3) {
            $this->logCallbackEvent($data, null, false, false, 'bad_callback_data');
            $this->answerCallback($callbackQuery, 'Некорректная кнопка.');

            return response()->json(['ok' => true, 'skipped' => 'bad_callback_data']);
        }

        [, $action, $userId] = $parts;

        $chatId = (string) data_get($callbackQuery, 'message.chat.id');
        $allowedChatIds = config('services.telegram.work_allowed_chat_ids', []);

        if (! empty($allowedChatIds) && ! in_array($chatId, $allowedChatIds, true)) {
            $this->logCallbackEvent($data, null, null, false, 'chat_not_allowed');
            $this->answerCallback($callbackQuery, 'Нет доступа к этому чату');

            return response()->json([
                'ok' => true,
                'skipped' => 'chat_not_allowed',
                'chat_id' => $chatId,
            ]);
        }

        $user = User::find($userId);

        if (! $user) {
            $this->logCallbackEvent($data, false, false, false, 'user_not_found');
            $this->answerCallback($callbackQuery, 'Пользователь не найден');

            return response()->json(['ok' => true, 'skipped' => 'user_not_found']);
        }

        $fromTelegramId = data_get($callbackQuery, 'from.id');

        $moderator = $fromTelegramId
            ? User::where('telegram_id', (string) $fromTelegramId)->first()
            : null;

        if (! $this->canReviewRequests($moderator)) {
            $this->logCallbackEvent($data, $moderator !== null, true, false, 'authorization_denied');
            $this->answerCallback($callbackQuery, 'Недостаточно прав');

            return response()->json(['ok' => true, 'skipped' => 'reviewer_not_allowed']);
        }

        if ($user->status !== 'pending') {
            $this->logCallbackEvent($data, true, true, true, 'access_already_reviewed');
            $this->answerCallback($callbackQuery, 'По пользователю уже принято решение');
            $this->syncExistingAccessMessage($callbackQuery, $user);

            return response()->json(['ok' => true, 'skipped' => 'access_already_reviewed']);
        }

        $moderatorText = $this->telegramUserText($callbackQuery['from'] ?? []);

        if (! in_array($action, ['approve', 'reject'], true)) {
            $this->logCallbackEvent($data, true, true, true, 'unknown_action');
            $this->answerCallback($callbackQuery, 'Неизвестное действие');

            return response()->json(['ok' => true, 'skipped' => 'unknown_action']);
        }

        $this->answerCallback(
            $callbackQuery,
            $action === 'approve' ? 'Обрабатываем одобрение' : 'Обрабатываем отклонение',
        );

        $decisionApplied = false;

        DB::transaction(function () use (&$user, $action, $moderator, &$decisionApplied): void {
            $lockedUser = User::query()->lockForUpdate()->find($user->id);

            if (! $lockedUser || $lockedUser->status !== 'pending') {
                return;
            }

            // Bypass the UserObserver here. It sends Telegram synchronously;
            // a slow/failing API call must never turn a committed approval
            // into a webhook 500/retry.
            $lockedUser->forceFill([
                'status' => $action === 'approve' ? 'approved' : 'rejected',
                'approved_at' => $action === 'approve' ? now() : $lockedUser->approved_at,
                'approved_by' => $moderator?->id,
            ])->saveQuietly();

            $user = $lockedUser;
            $decisionApplied = true;
        });

        if (! $decisionApplied) {
            $this->logCallbackEvent($data, true, true, true, 'access_already_reviewed');
            $this->answerCallback($callbackQuery, 'Решение уже принято');
            $this->syncExistingAccessMessage($callbackQuery, $user->fresh());

            return response()->json(['ok' => true, 'skipped' => 'access_already_reviewed']);
        }

        if ($action === 'approve') {

            try {
                app(TelegramUserNotificationService::class)->accessApproved($user);
            } catch (\Throwable $e) {
                Log::warning('Telegram access approval notification failed after decision', [
                    'callback_received' => true,
                    'callback_type' => 'access',
                    'callback_action' => 'approve',
                    'handler_result' => 'decision_saved_notification_failed',
                    'exception' => class_basename($e),
                ]);
            }

            $statusText = '✅ <b>Доступ одобрен</b>';
        } else {
            $statusText = '❌ <b>Доступ отклонён</b>';
        }

        try {
            $handlerResult = $this->editAccessMessage($callbackQuery, $user, $statusText, $moderatorText)
                ? 'handled'
                : 'decision_saved_edit_failed';
        } catch (\Throwable $e) {
            Log::warning('Telegram access callback message edit failed after decision', [
                'callback_received' => true,
                'callback_type' => 'access',
                'callback_action' => $action,
                'handler_result' => 'decision_saved_edit_failed',
                'exception' => class_basename($e),
            ]);
            $handlerResult = 'decision_saved_edit_failed';
        }

        $this->logCallbackEvent($data, $moderator !== null, true, true, $handlerResult);

        return response()->json(['ok' => true]);
    }

    private function syncExistingAccessMessage(array $callbackQuery, User $user): void
    {
        $reviewer = $user->approved_by ? User::find($user->approved_by) : null;
        $status = $user->status === 'approved' ? '✅ <b>Доступ одобрен</b>' : '❌ <b>Доступ отклонён</b>';

        try {
            if (! $this->editAccessMessage($callbackQuery, $user, $status, $reviewer?->name ?: 'не указан')) {
                Log::warning('Telegram access message reconciliation was rejected.', ['user_id' => $user->id]);
            }
        } catch (\Throwable $exception) {
            Log::warning('Telegram access message reconciliation failed.', ['user_id' => $user->id, 'exception' => class_basename($exception)]);
        }
    }

    private function handleDayOffDayCallback(array $callbackQuery)
    {
        $data = $callbackQuery['data'] ?? '';
        $parts = explode(':', $data);

        if (count($parts) !== 3) {
            $this->logCallbackEvent($data, null, false, false, 'bad_dayoffday_callback');
            $this->answerCallback($callbackQuery, 'Некорректная кнопка заявки.');

            return response()->json(['ok' => true, 'skipped' => 'bad_dayoffday_callback']);
        }

        [, $action, $dayId] = $parts;

        $chatId = (string) data_get($callbackQuery, 'message.chat.id');
        $requestChatId = (string) config('services.telegram.chat_id_formweekend', '');
        $requestThreadId = config('services.telegram.thread_id_formweekend');
        $callbackThreadId = data_get($callbackQuery, 'message.message_thread_id');

        if (blank($requestChatId)
            || $chatId !== $requestChatId
            || (filled($requestThreadId) && filled($callbackThreadId) && (string) $callbackThreadId !== (string) $requestThreadId)) {
            $this->logCallbackEvent($data, null, null, false, 'dayoffday_wrong_destination');
            $this->answerCallback($callbackQuery, 'Кнопка не из чата заявок');

            return response()->json(['ok' => true, 'skipped' => 'dayoffday_wrong_destination']);
        }

        if (! in_array($action, ['approve', 'reject'], true)) {
            $this->logCallbackEvent($data, null, null, null, 'unknown_dayoffday_action');
            $this->answerCallback($callbackQuery, 'Неизвестное действие');

            return response()->json(['ok' => true, 'skipped' => 'unknown_dayoffday_action']);
        }

        $day = DayOffRequestDay::with([
            'request.user',
            'request.days',
        ])->find($dayId);

        if (! $day) {
            $this->logCallbackEvent($data, false, false, false, 'dayoffday_not_found');
            $this->answerCallback($callbackQuery, 'Дата не найдена');

            return response()->json(['ok' => true, 'skipped' => 'dayoffday_not_found']);
        }

        $dayOffRequest = $day->request;

        if (! $dayOffRequest) {
            $this->logCallbackEvent($data, false, false, false, 'dayoff_request_not_found');
            $this->answerCallback($callbackQuery, 'Заявка не найдена');

            return response()->json(['ok' => true, 'skipped' => 'dayoff_request_not_found']);
        }

        $fromTelegramId = data_get($callbackQuery, 'from.id');

        $reviewer = $fromTelegramId
            ? User::where('telegram_id', (string) $fromTelegramId)->first()
            : null;

        if (! $this->canReviewRequests($reviewer)) {
            $this->logCallbackEvent($data, $reviewer !== null, true, false, 'authorization_denied');
            $this->answerCallback($callbackQuery, 'Недостаточно прав');

            return response()->json(['ok' => true, 'skipped' => 'reviewer_not_allowed']);
        }

        if ($dayOffRequest->telegram_review_version !== null) {
            $this->answerCallback($callbackQuery, 'Откройте кнопку «Рассмотреть заявку».');
            return response()->json(['ok' => true, 'skipped' => 'compact_review_required']);
        }

        if ($day->status !== 'pending') {
            $this->logCallbackEvent($data, true, true, true, 'dayoffday_already_reviewed');
            $this->answerCallback($callbackQuery, $day->status === 'approved' ? 'Дата уже одобрена' : 'Дата уже отклонена');

            $dayOffRequest->load(['user', 'days.reviewer']);
            $this->syncDayOffRequestMessage($callbackQuery, $dayOffRequest, $action);

            return response()->json(['ok' => true, 'skipped' => 'dayoffday_already_reviewed']);
        }

        $status = $action === 'approve' ? 'approved' : 'rejected';

        $decisionApplied = false;
        $calendarConflict = null;

        DB::transaction(function () use (&$day, &$dayOffRequest, $status, $reviewer, &$decisionApplied, &$calendarConflict): void {
            $employee = User::query()->whereKey($day->user_id)->lockForUpdate()->firstOrFail();
            $lockedDay = DayOffRequestDay::query()->lockForUpdate()->find($day->id);

            if (! $lockedDay || $lockedDay->status !== 'pending') {
                return;
            }

            $lockedRequest = DayOffRequest::query()->lockForUpdate()->find($lockedDay->day_off_request_id);

            if (! $lockedRequest || $lockedRequest->telegram_review_version !== null) {
                return;
            }

            if ($status === 'approved') {
                $calendarConflict = app(\App\Services\Calendar\EmployeeCalendarConflictService::class)
                    ->reason($employee, $lockedDay->date->toDateString(), 'day_off', (int) $lockedDay->id);
                if ($calendarConflict !== null) {
                    return;
                }
            }

            $reviewedAt = now('Europe/Rome');

            $lockedDay->forceFill([
                'status' => $status,
                'reviewed_at' => $reviewedAt,
                'reviewed_by' => $reviewer->id,
            ])->save();

            $lockedRequest->forceFill([
                'reviewed_at' => $reviewedAt,
                'reviewed_by' => $reviewer->id,
            ])->save();

            $lockedRequest->syncStatusAndNotify();
            $day = $lockedDay;
            $dayOffRequest = $lockedRequest;
            $decisionApplied = true;
        });

        if ($calendarConflict !== null) {
            $this->logCallbackEvent($data, true, true, true, 'dayoffday_calendar_conflict');
            $this->answerCallback($callbackQuery, $calendarConflict);

            return response()->json(['ok' => true, 'skipped' => 'calendar_conflict']);
        }

        if (! $decisionApplied) {
            $this->logCallbackEvent($data, true, true, true, 'dayoffday_already_reviewed');
            $this->answerCallback($callbackQuery, 'Решение уже принято');

            $dayOffRequest->refresh();
            $dayOffRequest->load(['user', 'days.reviewer']);
            $this->syncDayOffRequestMessage($callbackQuery, $dayOffRequest, $action);

            return response()->json(['ok' => true, 'skipped' => 'dayoffday_already_reviewed']);
        }

        $this->answerCallback(
            $callbackQuery,
            $status === 'approved' ? 'Дата одобрена' : 'Дата отклонена',
        );

        $dayOffRequest->refresh();
        $dayOffRequest->load(['user', 'days.reviewer']);

        $handlerResult = $this->syncDayOffRequestMessage($callbackQuery, $dayOffRequest, $action)
            ? 'handled' : 'decision_saved_edit_failed';

        $this->logCallbackEvent($data, $reviewer !== null, true, true, $handlerResult);

        return response()->json(['ok' => true]);
    }

    private function syncDayOffRequestMessage(array $callbackQuery, DayOffRequest $dayOffRequest, string $action): bool
    {
        if ($dayOffRequest->fresh()?->telegram_review_version !== null) {
            return true;
        }
        try {
            $edited = $this->editDayOffRequestMessage($callbackQuery, $dayOffRequest);

            if ($edited) {
                return true;
            }
        } catch (\Throwable $e) {
            Log::warning('Telegram day-off message edit failed', [
                'request_id' => $dayOffRequest->id,
                'callback_action' => $action,
                'exception' => class_basename($e),
            ]);

            return false;
        }

        Log::warning('Telegram day-off message edit was rejected', [
            'request_id' => $dayOffRequest->id,
            'callback_action' => $action,
        ]);

        return false;
    }

    private function canReviewRequests(?User $user): bool
    {
        return $user !== null
            && $user->status === 'approved'
            && $user->is_active !== false
            && in_array($user->role, ['admin', 'supervisor'], true);
    }

    private function logCallbackEvent(
        string $data,
        ?bool $telegramUserFound,
        ?bool $applicationFound,
        ?bool $authorizationPassed,
        string $handlerResult,
    ): void {
        $parts = explode(':', $data, 3);

        Log::info('Telegram callback result', [
            'callback_received' => true,
            'callback_type' => $parts[0] ?? 'unknown',
            'callback_action' => $parts[1] ?? 'unknown',
            'telegram_user_found' => $telegramUserFound,
            'application_found' => $applicationFound,
            'authorization_passed' => $authorizationPassed,
            'handler_result' => $handlerResult,
            'duration_ms' => $this->callbackStartedAt !== null
                ? round((hrtime(true) - $this->callbackStartedAt) / 1_000_000, 2)
                : null,
        ]);
    }

    private function editAccessMessage(
        array $callbackQuery,
        User $user,
        string $statusText,
        string $moderatorText
    ): bool {
        $chatId = data_get($callbackQuery, 'message.chat.id');
        $messageId = data_get($callbackQuery, 'message.message_id');

        if (! $chatId || ! $messageId) {
            return false;
        }

        $fallbackHtml = implode("\n", [
            '<b>Заявка на доступ</b>',
            '',
            '<b>Имя:</b> '.e($user->name ?: 'Без имени'),
            '<b>Telegram:</b> '.e($user->telegram_username ? '@'.$user->telegram_username : '—'),
            '',
            $statusText,
            '<b>Решение принял:</b> '.e($moderatorText),
            '<b>Время:</b> '.($user->approved_at ?? $user->updated_at)->timezone('Europe/Rome')->format('d.m.Y H:i'),
        ]);

        $context = [
            'operation_key' => 'access:review-message:'.$user->id.':'.$user->status,
            'notification_type' => 'user_access', 'method' => 'editMessageText', 'bot' => 'work',
            'chat_id' => (string) $chatId, 'source_type' => 'User', 'source_id' => $user->id,
        ];
        $monitor = app(TelegramOutboundMonitor::class);
        $monitor->expect($context);

        return $monitor->withContext($context, fn () => app(TelegramBotService::class)->editMessage(
            chatId: (string) $chatId,
            messageId: (int) $messageId,
            forceLegacy: true,
            richMessage: app(TelegramRichMessageBuilder::class)->build(
                title: 'Заявка на доступ',
                status: strip_tags($statusText),
                fields: [
                    'Имя' => $user->name ?: 'Без имени',
                    'Telegram' => $user->telegram_username ? '@'.$user->telegram_username : '—',
                ],
                notice: 'Решение принял: '.$moderatorText,
            ),
            fallbackHtml: $fallbackHtml,
            replyMarkup: ['inline_keyboard' => []],
        ));
    }

    private function editDayOffRequestMessage(
        array $callbackQuery,
        DayOffRequest $dayOffRequest,
    ): bool {
        $chatId = data_get($callbackQuery, 'message.chat.id');
        $messageId = data_get($callbackQuery, 'message.message_id');

        if (! $chatId || ! $messageId) {
            return false;
        }

        $user = $dayOffRequest->user;

        Carbon::setLocale('ru');

        $name = $user?->name ?: 'Неизвестный пользователь';

        $employeeText = $user?->telegram_id
            ? '<a href="tg://user?id='.e((string) $user->telegram_id).'">'.e($name).'</a>'
            : e($name);

        $dipText = isset($user?->dip)
            ? ($user->dip ? 'dip' : 'no dip')
            : '—';

        $sortedDays = $dayOffRequest->days->sortBy('date');
        $statuses = $sortedDays->pluck('status');
        $hasPending = $statuses->contains('pending');
        $hasApproved = $statuses->contains('approved');
        $hasRejected = $statuses->contains('rejected');
        $overallStatus = match (true) {
            $hasPending && ($hasApproved || $hasRejected) => 'частично рассмотрена',
            $hasPending => 'ожидает',
            $hasApproved && $hasRejected => 'смешанный результат',
            $hasApproved => 'одобрена',
            $hasRejected => 'отклонена',
            default => 'ожидает',
        };

        $message = [];
        $message[] = '📌 <b>Запрос на выходной</b>';
        $message[] = '';
        $message[] = '👤 <b>Сотрудник:</b> '.$employeeText;
        $message[] = '🏷️ <b>Dip:</b> '.e($dipText);
        $message[] = '';
        $message[] = '📅 <b>Даты:</b>';

        foreach ($sortedDays as $day) {
            $icon = match ($day->status) {
                'approved' => '✅',
                'rejected' => '❌',
                default => '⏳',
            };

            $date = Carbon::parse($day->date)->translatedFormat('d.m.Y (l)');

            $decision = match ($day->status) {
                'approved' => 'одобрено',
                'rejected' => 'отклонено',
                default => 'ожидает',
            };
            if ($day->status !== 'pending') {
                $reviewer = $day->reviewer?->name ?: 'руководитель не указан';
                $decision .= ' — '.$reviewer;

                if ($day->reviewed_at) {
                    $decision .= ', '.$day->reviewed_at->copy()->setTimezone('Europe/Rome')->format('d.m.Y H:i');
                }
            }

            $message[] = "{$icon} <b>{$date}</b> — ".e($decision);
        }

        $message[] = '';
        $message[] = '<b>Статус заявки:</b> '.e($overallStatus);

        if (filled($dayOffRequest->reason)) {
            $message[] = '';
            $message[] = '💬 <b>Причина:</b>';
            $message[] = '<blockquote>'.e(trim((string) $dayOffRequest->reason)).'</blockquote>';
        }

        $keyboard = [];

        foreach ($sortedDays as $day) {
            if ($day->status !== 'pending') {
                continue;
            }

            $date = Carbon::parse($day->date)->format('d.m');

            $keyboard[] = [
                [
                    'text' => "✅ {$date}",
                    'callback_data' => 'dayoffday:approve:'.$day->id,
                ],
                [
                    'text' => "❌ {$date}",
                    'callback_data' => 'dayoffday:reject:'.$day->id,
                ],
            ];
        }

        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'text' => implode("\n", $message),
        ];

        if (! empty($keyboard)) {
            $payload['reply_markup'] = [
                'inline_keyboard' => $keyboard,
            ];
        } else {
            $payload['reply_markup'] = [
                'inline_keyboard' => [],
            ];
        }

        $version = substr(hash('sha256', $sortedDays->map(fn ($day) => $day->id.':'.$day->status.':'.$day->reviewed_at?->toISOString())->implode('|')), 0, 16);
        $context = [
            'operation_key' => 'day_off:review-message:'.$dayOffRequest->id.':'.$version,
            'notification_type' => 'day_off', 'method' => 'editMessageText', 'bot' => 'work',
            'chat_id' => (string) $chatId,
            'source_type' => 'DayOffRequest', 'source_id' => $dayOffRequest->id,
        ];
        $monitor = app(TelegramOutboundMonitor::class);
        $monitor->expect($context);

        return $monitor->withContext($context, fn () => app(TelegramBotService::class)->editMessage(
            chatId: (string) $chatId,
            messageId: (int) $messageId,
            forceLegacy: true,
            richMessage: app(TelegramRichMessageBuilder::class)->build(
                title: 'Заявка на выходной',
                status: $overallStatus,
                fields: [
                    'Сотрудник' => $name,
                    'Dip' => $dipText,
                    'Даты' => $sortedDays->map(fn ($day) => Carbon::parse($day->date)->translatedFormat('d.m.Y (l)'))->implode(', '),
                ],
                body: $dayOffRequest->reason,
                results: $sortedDays->map(function ($day) {
                    $status = match ($day->status) {
                        'approved' => 'одобрено',
                        'rejected' => 'отклонено',
                        default => 'ожидает решения',
                    };

                    return Carbon::parse($day->date)->translatedFormat('d F').' — '.$status;
                })->all(),
                notice: 'Статус заявки: '.$overallStatus,
            ),
            fallbackHtml: $payload['text'],
            replyMarkup: $payload['reply_markup'],
        ));
    }

    private function answerCallback(array $callbackQuery, string $text, bool $showAlert = false): void
    {
        app(TelegramWorkCallbackFeedback::class)->answer(
            $callbackQuery,
            $text,
            $this->telegramApiUrl('answerCallbackQuery'),
            $this->callbackStartedAt,
            $showAlert,
        );
    }

    private function sendPrivateFallbackMessageStrict(array $message): void
    {
        if (! config('services.telegram.main_bot_auto_replies_enabled', false)) {
            return;
        }

        $chatId = data_get($message, 'chat.id');

        if (! $chatId) {
            return;
        }

        $messageKey = data_get($message, 'message_id')
            ?: sha1(json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $cacheKey = 'telegram_private_fallback_sent:'.$chatId.':'.$messageKey;

        if (! Cache::add($cacheKey, true, now()->addDay())) {
            return;
        }

        try {
            $response = Http::withOptions([
                'force_ip_resolve' => config('services.telegram.ip_resolve', 'v6'),
            ])->timeout(3)
                ->connectTimeout(1)
                ->post($this->telegramApiUrl('sendMessage'), [
                    'chat_id' => $chatId,
                    'text' => "\u{042F} \u{043D}\u{0435} \u{043E}\u{0431}\u{0440}\u{0430}\u{0431}\u{0430}\u{0442}\u{044B}\u{0432}\u{0430}\u{044E} \u{043B}\u{0438}\u{0447}\u{043D}\u{044B}\u{0435} \u{0441}\u{043E}\u{043E}\u{0431}\u{0449}\u{0435}\u{043D}\u{0438}\u{044F}. \u{0418}\u{0441}\u{043F}\u{043E}\u{043B}\u{044C}\u{0437}\u{0443}\u{0439}\u{0442}\u{0435} \u{0440}\u{0430}\u{0431}\u{043E}\u{0447}\u{0438}\u{0439} \u{0447}\u{0430}\u{0442}.",
                    'disable_web_page_preview' => true,
                ]);
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);

            throw $e;
        }

        if (! $response->successful()) {
            Cache::forget($cacheKey);
        }
    }

    private function telegramApiUrl(string $method): string
    {
        return 'https://api.telegram.org/bot'
            .config('services.telegram.bot_token')
            .'/'
            .$method;
    }

    private function telegramUserText(array $from): string
    {
        $name = trim(collect([
            $from['first_name'] ?? null,
            $from['last_name'] ?? null,
        ])->filter()->implode(' '));

        if (! empty($from['username'])) {
            return '@'.$from['username'];
        }

        return $name ?: 'Неизвестно';
    }
}
