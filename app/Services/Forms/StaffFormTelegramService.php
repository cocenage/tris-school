<?php

namespace App\Services\Forms;

use App\Models\FeedbackSuggestion;
use App\Models\SalaryQuestion;
use App\Models\ScheduleQuestion;
use App\Models\User;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOutboundMonitor;
use App\Services\Telegram\TelegramRichMessageBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class StaffFormTelegramService
{
    public function sendSalaryQuestion(SalaryQuestion $record): void
    {
        $record->loadMissing('user');

        if (app(SalaryQuestionDecisionService::class)->enabled()) {
            $record->refresh();
            $hadSource = filled($record->telegram_source_message_id);
            app(TelegramSalaryQuestionService::class)->sendCreated($record);
            // Do not resend files for cards created before per-file delivery existed.
            if (! $hadSource) {
                $this->queueAttachments('salary', $record->fresh());
            }
            return;
        }

        $this->send(
            title: '💰 Новый вопрос по зарплате',
            typeLabel: 'Вопрос по зарплате',
            user: $record->user,
            type: $record->type,
            comment: $record->comment,
            attachments: $record->attachments ?? [],
            adminUrl: url('/admin/salary-questions/' . $record->id . '/edit'),
            threadId: config('services.staff_forms.salary_thread_id'),
            source: $record,
            operationKey: 'salary_question:'.$record->id,
        );
    }

    public function sendScheduleQuestion(ScheduleQuestion $record): void
    {
        $record->loadMissing('user');

        if (app(ScheduleQuestionDecisionService::class)->enabled()) {
            $record->refresh();
            $hadSource = filled($record->telegram_source_message_id);
            app(TelegramScheduleQuestionService::class)->sendCreated($record);
            // Do not resend files for cards created before per-file delivery existed.
            if (! $hadSource) {
                $this->queueAttachments('schedule', $record->fresh());
            }
            return;
        }

        $this->send(
            title: '📅 Новый вопрос по графику',
            typeLabel: 'Вопрос по графику',
            user: $record->user,
            type: $record->type,
            comment: $record->comment,
            attachments: $record->attachments ?? [],
            adminUrl: url('/admin/schedule-questions/' . $record->id . '/edit'),
            threadId: config('services.staff_forms.schedule_thread_id'),
            source: $record,
            operationKey: 'schedule_question:'.$record->id,
        );
    }

    public function sendFeedbackSuggestion(FeedbackSuggestion $record): void
    {
        $record->loadMissing('user');

        if (app(FeedbackSuggestionDecisionService::class)->enabled()) {
            $record->refresh();
            $hadSource = filled($record->telegram_source_message_id);
            app(TelegramFeedbackSuggestionService::class)->sendCreated($record);
            // Do not resend files for cards created before per-file delivery existed.
            if (! $hadSource) {
                $this->queueAttachments('feedback', $record->fresh());
            }
            return;
        }

        $this->send(
            title: '💡 Новое обращение',
            typeLabel: 'Обратная связь',
            user: $record->user,
            type: $record->type,
            comment: $record->comment,
            attachments: $record->attachments ?? [],
            adminUrl: url('/admin/feedback-suggestions/' . $record->id . '/edit'),
            threadId: config('services.staff_forms.feedback_thread_id'),
            source: $record,
            operationKey: 'feedback_suggestion:'.$record->id,
        );
    }

    protected function queueAttachments(string $kind, ?Model $record): void
    {
        if (! $record?->telegram_source_message_id) {
            return;
        }
        foreach ($record->attachments ?? [] as $file) {
            \App\Jobs\DeliverStaffFormAttachment::dispatch(
                $kind, (int) $record->id, \App\Jobs\DeliverStaffFormAttachment::fingerprint($file),
            )->afterCommit();
        }
    }

    protected function telegramUserLink(?User $user): string
    {
        if (! $user) {
            return 'Неизвестный сотрудник';
        }

        $name = e($user->name ?? 'Сотрудник');

        if (filled($user->telegram_username)) {
            $username = ltrim($user->telegram_username, '@');

            return '<a href="https://t.me/' . e($username) . '">' . $name . '</a>';
        }

        if (filled($user->telegram_id)) {
            return '<a href="tg://user?id=' . e((string) $user->telegram_id) . '">' . $name . '</a>';
        }

        return $name;
    }

    protected function send(
        string $title,
        string $typeLabel,
        ?User $user,
        string $type,
        string $comment,
        array $attachments,
        string $adminUrl,
        mixed $threadId = null,
        ?Model $source = null,
        ?string $operationKey = null,
    ): void {
        $token = config('services.telegram.bot_token');
        $chatId = config('services.staff_forms.chat_id');

        if (blank($token) || blank($chatId)) {
            Log::warning('Staff form telegram skipped: missing credentials');

            return;
        }

        $context = [
            'operation_key' => $operationKey,
            'notification_type' => 'staff_form', 'bot' => 'work',
            'chat_id' => (string) $chatId, 'message_thread_id' => $threadId,
            'source_type' => $source ? class_basename($source) : null,
            'source_id' => $source?->getKey(),
        ];
        $monitor = app(TelegramOutboundMonitor::class);
        $monitor->expect($context);

        $message = [];

        $message[] = "<b>{$title}</b>";
        $message[] = '';
        $message[] = '👤 <b>Сотрудник:</b> ' . $this->telegramUserLink($user);
        $message[] = '🏷️ <b>Категория:</b> ' . e($typeLabel);
        $message[] = '📌 <b>Тема:</b> ' . e($type);
        $message[] = '';
        $message[] = '💬 <b>Комментарий:</b>';
        $message[] = '<blockquote>' . e(trim($comment)) . '</blockquote>';

        if (! empty($attachments)) {
            $message[] = '';
            $message[] = '📎 <b>Прикреплено файлов:</b> ' . count($attachments);
        }

        $payload = [
            'chat_id' => $chatId,
            'text' => implode("\n", $message),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => [
                'inline_keyboard' => [
                    [
                        [
                            'text' => '⚡ Открыть заявку',
                            'url' => $adminUrl,
                        ],
                    ],
                    [
                        [
                            'text' => '👤 Сотрудники',
                            'url' => url('/admin/users'),
                        ],
                        [
                            'text' => '📊 Панель',
                            'url' => url('/admin'),
                        ],
                    ],
                ],
            ],
        ];

        if (filled($threadId)) {
            $payload['message_thread_id'] = (int) $threadId;
        }

        $rich = app(TelegramRichMessageBuilder::class)->build(
            title: strip_tags($title),
            status: 'Новое обращение',
            fields: [
                'Сотрудник' => strip_tags($this->telegramUserLink($user)),
                'Категория' => $typeLabel,
                'Тема' => $type,
            ],
            body: trim($comment),
            notice: ! empty($attachments) ? 'Прикреплено файлов: ' . count($attachments) : null,
        );

        $messageId = $monitor->withContext($context, fn () => app(TelegramBotService::class)->sendRichMessage(
            chatId: (string) $chatId,
            richMessage: $rich,
            fallbackHtml: $payload['text'],
            threadId: filled($threadId) ? (string) $threadId : null,
            replyMarkup: $payload['reply_markup'],
        ));

        if (! $messageId) {
            Log::error('Staff form telegram send failed', [
                'thread_id' => $threadId,
            ]);

            throw new \RuntimeException('Telegram rejected staff form notification.');
        }

        $monitor->withContext($context, fn () => $this->sendAttachments(
            token: $token, chatId: $chatId, threadId: $threadId, attachments: $attachments,
        ));
    }

    protected function sendAttachments(
        string $token,
        string $chatId,
        mixed $threadId,
        array $attachments,
    ): void {
        if (empty($attachments)) {
            return;
        }

        $photos = collect($attachments)
            ->filter(function (array $file) {
                return str_starts_with((string) ($file['mime'] ?? ''), 'image/')
                    && filled($file['path'] ?? null);
            })
            ->values();

        if ($photos->isEmpty()) {
            return;
        }

        foreach ($photos->chunk(10) as $chunk) {
            $media = $chunk
                ->map(function (array $file, int $index) {
                    $url = asset('storage/' . ltrim($file['path'], '/'));

                    return [
                        'type' => 'photo',
                        'media' => $url,
                        'caption' => $index === 0 ? '📎 Фото к заявке' : null,
                        'parse_mode' => 'HTML',
                    ];
                })
                ->values()
                ->all();

            $payload = [
                'chat_id' => $chatId,
                'media' => $media,
            ];

            if (filled($threadId)) {
                $payload['message_thread_id'] = (int) $threadId;
            }

            $response = Http::timeout(20)->post(
                "https://api.telegram.org/bot{$token}/sendMediaGroup",
                $payload
            );

            if ($response->failed()) {
                Log::error('Staff form telegram media group failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'thread_id' => $threadId,
                    'media' => $media,
                ]);

                throw new \RuntimeException('Telegram rejected staff form attachments.');
            }
        }
    }
}
