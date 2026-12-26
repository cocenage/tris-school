<?php

namespace App\Services\Forms;

use App\Models\StaffTextQuestion;
use App\Models\StaffTextQuestionDecision;
use App\Models\TelegramOutboundOperation;
use App\Models\User;
use App\Services\MobilePush\RequestNotification;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOutboundMonitor;
use App\Services\Telegram\TelegramRequestNotSent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

abstract class TelegramStaffTextQuestionService
{
    protected const KIND = 'salary';
    protected const KEY = 'salary_question';
    protected const RESOURCE = 'salary-questions';
    protected const TITLE = '💰 Вопрос по зарплате';
    protected const RESULT_TITLE = '💰 Ответ на вопрос по зарплате';

    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly TelegramOutboundMonitor $monitor,
        protected readonly StaffTextQuestionDecisionService $decisions,
    ) {}

    public function employeeName(?User $user): string
    {
        if (! $user) {
            return 'Неизвестный сотрудник';
        }

        return trim((string) $user->name)
            ?: (trim((string) $user->telegram_first_name.' '.(string) $user->telegram_last_name)
                ?: (filled($user->telegram_username) ? '@'.ltrim((string) $user->telegram_username, '@') : 'Сотрудник #'.$user->id));
    }

    private function short(string $text, int $limit): string
    {
        return e(Str::limit(trim($text), $limit));
    }

    public function keyboard(StaffTextQuestion $question): array
    {
        $rows = [];
        $bot = trim((string) config('services.telegram.bot_username'), ' @');
        if ($this->decisions->enabled() && preg_match('/^[a-z][a-z0-9_]{4,31}$/iD', $bot)
            && in_array($question->status, ['pending', 'in_progress'], true)) {
            $link = fn (string $action): string => 'https://t.me/'.$bot.'?startapp='.static::KIND.'_'.$question->id.'_'.$action.'&mode=compact';
            $rows[] = [['text' => static::KIND === 'feedback' ? '✍️ Ответить' : ($question->status === 'in_progress' ? 'Продолжить рассмотрение' : 'Рассмотреть заявку'),
                'url' => $link(static::KIND === 'feedback' ? 'reply' : 'review')]];
            return ['inline_keyboard' => $rows];
        }
        $rows[] = [['text' => 'Открыть заявку', 'url' => url('/admin/'.static::RESOURCE.'/'.$question->id.'/edit')]];

        return ['inline_keyboard' => $rows];
    }

    public function card(StaffTextQuestion $question, ?StaffTextQuestionDecision $decision = null): string
    {
        $question->loadMissing(['user', 'reviewer']);
        $lines = [
            ...TelegramRequestCard::header(static::TITLE, $question),
            '<b>Тема:</b> '.$this->short((string) $question->type, 200),
            '',
            '<b>Комментарий сотрудника:</b>',
            '<blockquote>'.$this->short((string) $question->comment, 1100).'</blockquote>',
            ...TelegramRequestCard::attachments($question->attachments ?? []),
            ...TelegramRequestCard::decision((string) $question->status),
        ];
        if ($decision) {
            $lines[] = '';
            $lines[] = '<b>'.match ($decision->status) {
                'reviewed' => 'Ответ сотруднику', 'approved' => 'Что будет сделано', 'rejected' => 'Причина отказа', default => 'Что проверяем',
            }.':</b>';
            $lines[] = $this->short($decision->comment, 1800);
            $lines[] = '';
            $lines[] = ($decision->status === 'in_progress' ? 'Ответственный: ' : 'Рассмотрел: ')
                .TelegramRequestCard::employee($question->reviewer);
            $lines[] = $decision->created_at->timezone('Europe/Rome')->format('d.m.Y · H:i');
            $lines[] = TelegramRequestCard::delivery($decision->delivery_status);
        }

        return TelegramRequestCard::fit(implode("\n", $lines), (string) $question->status);
    }

    public function sendCreated(StaffTextQuestion $question): bool
    {
        $question->refresh();
        if (filled($question->telegram_source_message_id)) {
            return false;
        }
        $chat = StaffFormAttachmentSyncService::chatId(static::KIND);
        $thread = (string) config('services.staff_forms.'.static::KIND.'_thread_id');
        $bot = trim((string) config('services.telegram.bot_username'), ' @');
        if ($chat === '' || $thread === '' || ! ctype_digit($thread)
            || ! filled(config('services.telegram.bot_token')) || ! preg_match('/^[a-z][a-z0-9_]{4,31}$/iD', $bot)) {
            throw new \RuntimeException('Salary Telegram destination is not configured.');
        }
        // Reuse the legacy operation key: retrying a pre-rollout notice must not post a second card.
        $key = static::KEY.':'.$question->id;
        $context = [
            'operation_key' => $key, 'notification_type' => static::KEY,
            'source_type' => class_basename($question), 'source_id' => $question->id,
            'bot' => 'work', 'chat_id' => $chat, 'message_thread_id' => $thread,
        ];
        if (! $this->monitor->reserveExpected($context)) {
            $receipt = TelegramOutboundOperation::query()->where('operation_key', $key)
                ->where('notification_type', static::KEY)->where('status', 'sent')
                ->where('chat_id', $chat)->where('message_thread_id', $thread)->first();
            if ($receipt?->telegram_message_id) {
                $this->rememberSource($question, $chat, $thread, (int) $receipt->telegram_message_id);
            }
            // An uncertain send is never repeated automatically.
            return false;
        }

        $decision = $question->decisions()->where('version', $question->decision_version)->first();
        try {
            $id = $this->monitor->withContext($context, fn () => $this->telegram->sendMessage(
                $chat, $this->card($question, $decision), $thread, replyMarkup: $this->keyboard($question),
            ));
        } catch (TelegramRequestNotSent $exception) {
            TelegramOutboundOperation::query()->where('operation_key', $key)
                ->whereIn('status', ['pending', 'uncertain'])->update(['status' => 'expected']);
            throw $exception;
        }
        if (! $id) {
            throw new \RuntimeException('Salary Telegram source delivery was not confirmed.');
        }

        $this->rememberSource($question, $chat, $thread, $id);

        return true;
    }

    private function rememberSource(StaffTextQuestion $question, string $chat, string $thread, int $id): void
    {
        $decisionId = \Illuminate\Support\Facades\DB::transaction(function () use ($question, $chat, $thread, $id) {
            $current = $question->newQuery()->lockForUpdate()->findOrFail($question->id);
            if (filled($current->telegram_source_message_id)) {
                return null;
            }
            $current->forceFill([
                'telegram_source_chat_id' => $chat, 'telegram_source_thread_id' => (int) $thread,
                'telegram_source_message_id' => $id,
            ])->saveQuietly();
            $decision = $current->decisions()->where('version', $current->decision_version)->first();
            if ($decision) {
                $decision->update(['card_sync_status' => 'pending', 'card_sync_attempts' => 0]);
            }
            return $decision?->id;
        }, 3);
        if ($decisionId) {
            try {
                \App\Jobs\DeliverSalaryQuestionDecision::dispatch($decisionId, static::KIND)->afterCommit();
            } catch (\Throwable $exception) {
                Log::warning('Late staff form card reconciliation could not be queued.', ['question_id' => $question->id]);
            }
        }
        $question->refresh();
    }

    public function deliverDecision(StaffTextQuestionDecision $decision): void
    {
        $question = $decision->question()->with('user')->first();
        if (! $question) {
            return;
        }

        $key = static::KEY.':decision:'.$question->id.':'.$decision->version;
        if ($decision->delivery_status === 'uncertain') {
            $receipt = TelegramOutboundOperation::query()->where('operation_key', $key)->where('status', 'sent')->first();
            if ($receipt?->telegram_message_id) {
                $decision->update(['delivery_status' => 'sent', 'telegram_message_id' => $receipt->telegram_message_id]);
            }
            return;
        }
        if ($decision->delivery_status !== 'pending') {
            return;
        }
        if (app(RequestNotification::class)->deliver((int) $question->user_id, static::KIND, (int) $question->id, $decision->status, $key)) {
            $decision->update(['delivery_status' => 'push_accepted']);
            return;
        }
        $chat = (string) $question->user?->telegram_id;
        if ($chat === '' || ! filled(config('services.telegram.bot_token'))) {
            $decision->update(['delivery_status' => 'failed']);
            return;
        }
        // Reserve before the external side effect. A crash or ambiguous HTTP response cannot cause a duplicate send.
        if ($decision->newQuery()->whereKey($decision->id)->where('delivery_status', 'pending')
            ->update(['delivery_status' => 'uncertain']) !== 1) {
            return;
        }
        $context = [
            'operation_key' => $key, 'notification_type' => static::KEY.'_result', 'bot' => 'work',
            'source_type' => class_basename($question), 'source_id' => $question->id, 'chat_id' => $chat,
        ];
        $this->monitor->expect($context);
        $text = implode("\n", [
            '<b>TRIS ACADEMY</b>', '<b>'.static::RESULT_TITLE.'</b>', '',
            '<b>Тема:</b> '.$this->short((string) $question->type, 200),
            '<b>Ваше обращение:</b> '.$this->short((string) $question->comment, 800), '',
            '<b>'.TelegramRequestCard::status($decision->status).'</b>',
            $this->short($decision->comment, 1800),
        ]);

        try {
            $id = $this->monitor->withContext($context, fn () => $this->telegram->sendMessage(
                $chat, $text, replyMarkup: ['inline_keyboard' => [[['text' => 'Открыть заявку', 'url' => route('page-applications', ['request' => static::KIND.':'.$question->id])]]]],
            ));
            if ($id) {
                $decision->update(['delivery_status' => 'sent', 'telegram_message_id' => $id]);
                return;
            }
            $receipt = TelegramOutboundOperation::query()->where('operation_key', $key)->first();
            if ($receipt?->status === 'failed' && $receipt->error_code >= 400 && $receipt->error_code < 500
                && $receipt->error_code !== 408) {
                $decision->update(['delivery_status' => 'failed']);
            }
        } catch (TelegramRequestNotSent $exception) {
            $decision->update(['delivery_status' => 'pending']);
            throw $exception;
        } catch (\Throwable $exception) {
            Log::warning('Salary decision delivery uncertain.', ['decision_id' => $decision->id, 'exception' => class_basename($exception)]);
        }
    }

    public function syncSource(StaffTextQuestion $question): bool
    {
        $question->refresh();
        $decision = $question->decisions()->where('version', $question->decision_version)->first();
        if (! $question->telegram_source_chat_id || ! $question->telegram_source_message_id) {
            $decision?->update(['card_sync_status' => 'superseded']);
            return false;
        }
        // Never edit a different chat/topic after a configuration change.
        if ((string) $question->telegram_source_chat_id !== StaffFormAttachmentSyncService::chatId(static::KIND)
            || (string) $question->telegram_source_thread_id !== (string) config('services.staff_forms.'.static::KIND.'_thread_id')) {
            $decision?->update(['card_sync_status' => 'failed', 'card_sync_attempts' => 5]);
            return false;
        }
        $html = $this->card($question, $decision);
        $context = [
            'operation_key' => static::KEY.':edit:'.$question->id.':'.($decision?->version ?? 0).':'.hash('sha256', $html),
            'notification_type' => static::KEY, 'method' => 'editMessageText', 'bot' => 'work',
            'source_type' => class_basename($question), 'source_id' => $question->id,
            'chat_id' => (string) $question->telegram_source_chat_id,
            'message_thread_id' => (string) $question->telegram_source_thread_id,
        ];
        $this->monitor->expect($context);
        try {
            $edited = $this->monitor->withContext($context, fn () => $this->telegram->editMessage(
                (string) $question->telegram_source_chat_id, (int) $question->telegram_source_message_id,
                [], $html, $this->keyboard($question), forceLegacy: true,
            ));
        } catch (\Throwable $exception) {
            $edited = false;
            Log::warning('Salary source card sync failed.', ['question_id' => $question->id, 'exception' => class_basename($exception)]);
        }
        if ($decision) {
            $decision->newQuery()->whereKey($decision->id)->where('card_sync_status', '!=', 'superseded')
                ->update(['card_sync_status' => $edited ? 'synced' : 'failed', 'card_sync_attempts' => min(5, $decision->card_sync_attempts + 1)]);
        }

        return $edited;
    }
}
