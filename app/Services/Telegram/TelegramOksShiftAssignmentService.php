<?php

namespace App\Services\Telegram;

use App\Models\TelegramOksShiftChange;
use App\Models\TelegramOksShiftDay;
use App\Models\TelegramOksShiftDistrict;
use App\Models\TelegramScheduledMessage;
use App\Models\TelegramTopic;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class TelegramOksShiftAssignmentService
{
    private const DISTRICT_CODES = [
        'la' => 'lambrate', 'lo' => 'lodi', 'ce' => 'certosa', 'na' => 'navigli', 'co' => 'como',
    ];

    private const PICKER_PAGE_SIZE = 30;

    public function __construct(private readonly TelegramBotService $telegram) {}

    public function openShiftForDate(CarbonImmutable $date): string
    {
        if (! $this->enabled()) {
            return 'disabled';
        }

        $romeDate = $date->setTimezone('Europe/Rome');
        $workDate = $romeDate->toDateString();

        if (TelegramOksShiftDay::query()->whereDate('work_date', $workDate)->exists()) {
            return 'duplicate';
        }

        $destination = $this->resolveDestination($romeDate);
        if ($destination === null) {
            return 'unconfigured';
        }

        try {
            $shift = DB::transaction(function () use ($workDate, $destination): TelegramOksShiftDay {
                $shift = TelegramOksShiftDay::query()->create([
                    'work_date' => $workDate,
                    'chat_id' => $destination['chat_id'],
                    'thread_id' => $destination['thread_id'],
                    'delivery_status' => 'sending',
                    'version' => 0,
                ]);

                foreach (ScheduledControlTypes::DISTRICTS as $district => $_label) {
                    $shift->districts()->create(['district_key' => $district]);
                }

                return $shift;
            });
        } catch (QueryException $exception) {
            if (TelegramOksShiftDay::query()->whereDate('work_date', $workDate)->exists()) {
                return 'duplicate';
            }

            throw $exception;
        }

        try {
            $messageId = $this->telegram->sendWorkControlMessage(
                $shift->chat_id,
                $this->renderMessage($shift),
                $shift->thread_id,
                $this->mainKeyboard($shift),
            );
        } catch (Throwable $exception) {
            $shift->forceFill(['delivery_status' => 'uncertain'])->save();
            Log::warning('OКС shift opening message outcome is uncertain.', [
                'exception' => class_basename($exception),
            ]);

            return 'uncertain';
        }

        if (! is_numeric($messageId)) {
            // A missing Telegram receipt is never treated as success or retried blindly.
            $shift->forceFill(['delivery_status' => 'uncertain'])->save();

            return 'uncertain';
        }

        $shift->forceFill([
            'telegram_message_id' => (int) $messageId,
            'delivery_status' => 'sent',
        ])->save();

        return 'sent';
    }

    public function handleCallback(array $callbackQuery): string
    {
        if (! $this->enabled()) {
            return 'disabled';
        }

        $parsed = $this->parseCallback((string) ($callbackQuery['data'] ?? ''));
        if ($parsed === null) {
            return 'invalid';
        }

        $actor = $this->activeApprovedUser(data_get($callbackQuery, 'from.id'));
        if ($actor === null || $actor->role !== 'admin') {
            return 'forbidden';
        }

        $message = is_array($callbackQuery['message'] ?? null) ? $callbackQuery['message'] : [];
        $result = 'stale';
        $shift = null;
        $district = null;
        $page = max(0, (int) $parsed['argument']);
        $interactionId = is_string($callbackQuery['id'] ?? null) ? $callbackQuery['id'] : null;

        try {
            $result = DB::transaction(function () use ($parsed, $message, $actor, $interactionId, &$shift, &$district, &$page): string {
                $shift = TelegramOksShiftDay::query()
                    ->whereDate('work_date', $parsed['date'])
                    ->lockForUpdate()
                    ->first();

                if ($shift === null || $shift->delivery_status !== 'sent' || ! $this->messageMatchesShift($message, $shift)) {
                    return 'stale';
                }

                if ($interactionId !== null && TelegramOksShiftChange::query()->where('interaction_id', $interactionId)->exists()) {
                    return 'duplicate';
                }

                if ((int) $shift->version !== $parsed['version']) {
                    return 'stale';
                }

                $district = $shift->districts()->where('district_key', $parsed['district'])->first();
                if ($district === null) {
                    return 'stale';
                }

                if ($parsed['action'] === 's') {
                    return 'picker';
                }

                if ($parsed['action'] === 'n') {
                    $page = (int) $parsed['argument'];

                    return 'picker';
                }

                if ($parsed['action'] === 'b') {
                    return 'updated';
                }

                if ($parsed['action'] === 'p') {
                    if (! ctype_digit($parsed['argument'])) {
                        return 'invalid_candidate';
                    }

                    $candidate = User::query()
                        ->whereKey((int) $parsed['argument'])
                        ->where('status', 'approved')
                        ->where('is_active', true)
                        ->whereNotNull('telegram_id')
                        ->where('telegram_id', '<>', '')
                        ->first();

                    if ($candidate === null) {
                        return 'invalid_candidate';
                    }

                    $previousId = $district->assigned_user_id;
                    if ((int) $previousId === (int) $candidate->id) {
                        return 'unchanged';
                    }

                    $district->forceFill(['assigned_user_id' => $candidate->id])->save();
                    $this->advanceVersion($shift, $parsed['version']);
                    $this->recordChange(
                        $district,
                        $previousId === null ? 'assigned' : 'reassigned',
                        $previousId,
                        $candidate->id,
                        null,
                        null,
                        $actor->id,
                        $interactionId,
                        $shift->telegram_message_id,
                    );

                    return 'assigned';
                }

                if ($parsed['action'] === 'z') {
                    $previousCount = $district->cleanings_count;
                    if ($previousCount === 0) {
                        return 'unchanged';
                    }

                    $district->forceFill(['cleanings_count' => 0])->save();
                    $this->advanceVersion($shift, $parsed['version']);
                    $this->recordChange(
                        $district,
                        'cleanings_count_set',
                        null,
                        null,
                        $previousCount,
                        0,
                        $actor->id,
                        $interactionId,
                        $shift->telegram_message_id,
                    );

                    return 'updated';
                }

                if ($parsed['action'] === 'c') {
                    $shift->forceFill([
                        'count_input_user_id' => $actor->id,
                        'count_input_district_key' => $district->district_key,
                    ])->save();
                    $this->advanceVersion($shift, $parsed['version']);
                    $this->recordChange(
                        $district,
                        'count_input_requested',
                        null,
                        null,
                        $district->cleanings_count,
                        $district->cleanings_count,
                        $actor->id,
                        $interactionId,
                        $shift->telegram_message_id,
                    );

                    return 'updated';
                }

                return 'invalid';
            });
        } catch (StaleOksShiftVersion) {
            $result = 'stale';
        } catch (QueryException $exception) {
            if ($interactionId !== null && TelegramOksShiftChange::query()->where('interaction_id', $interactionId)->exists()) {
                return 'duplicate';
            }

            throw $exception;
        }

        if ($shift !== null && in_array($result, ['assigned', 'updated', 'unchanged', 'stale', 'picker'], true)) {
            $shift->refresh()->load('districts.assignedUser');
            $keyboard = $result === 'picker' && $district !== null
                ? $this->candidateKeyboard($shift, $district, $page)
                : $this->mainKeyboard($shift);
            $suffix = $result === 'picker' && $district !== null
                ? "\n\n<b>Выберите дежурного для района ".e(ScheduledControlTypes::DISTRICTS[$district->district_key]).":</b>"
                : '';
            $this->editShiftMessage($shift, $keyboard, $suffix);
        }

        return $result;
    }

    /** Returns null unless this is a reply to today's OКС opening message. */
    public function handleTextReply(array $message): ?string
    {
        if (! $this->enabled() || ! $this->isShiftMessageReply($message)) {
            return null;
        }

        $shift = TelegramOksShiftDay::query()
            ->where('telegram_message_id', data_get($message, 'reply_to_message.message_id'))
            ->where('chat_id', (string) data_get($message, 'chat.id'))
            ->where('thread_id', data_get($message, 'message_thread_id') === null ? null : (string) data_get($message, 'message_thread_id'))
            ->whereDate('work_date', CarbonImmutable::now('Europe/Rome')->toDateString())
            ->where('delivery_status', 'sent')
            ->first();

        if ($shift === null || $shift->count_input_user_id === null || $shift->count_input_district_key === null) {
            return 'stale';
        }

        $actor = $this->activeApprovedUser(data_get($message, 'from.id'));
        if ($actor === null || $actor->role !== 'admin' || (int) $shift->count_input_user_id !== (int) $actor->id) {
            return 'forbidden';
        }

        $raw = mb_strtolower(trim((string) ($message['text'] ?? '')));
        if ($raw === 'неизвестно' || $raw === '?') {
            $count = null;
        } elseif (preg_match('/^\d{1,5}$/u', $raw) === 1 && (int) $raw <= 65535) {
            $count = (int) $raw;
        } else {
            return 'invalid_count';
        }

        $district = null;
        $interactionId = $this->messageInteractionId($message);
        try {
            $status = DB::transaction(function () use ($shift, $actor, $count, $interactionId, $message, &$district): string {
                if (TelegramOksShiftChange::query()->where('interaction_id', $interactionId)->exists()) {
                    return 'duplicate';
                }

                $lockedShift = TelegramOksShiftDay::query()->whereKey($shift->id)->lockForUpdate()->first();
                if ($lockedShift === null
                    || (int) $lockedShift->count_input_user_id !== (int) $actor->id
                    || $lockedShift->count_input_district_key === null) {
                    return 'stale';
                }

                $district = $lockedShift->districts()->where('district_key', $lockedShift->count_input_district_key)->first();
                if ($district === null) {
                    return 'stale';
                }

                $previousCount = $district->cleanings_count;
                $district->forceFill(['cleanings_count' => $count])->save();
                $lockedShift->forceFill(['count_input_user_id' => null, 'count_input_district_key' => null])->save();
                $this->advanceVersion($lockedShift, (int) $lockedShift->version);
                $this->recordChange(
                    $district,
                    'cleanings_count_set',
                    null,
                    null,
                    $previousCount,
                    $count,
                    $actor->id,
                    $interactionId,
                    is_numeric(data_get($message, 'message_id')) ? (int) data_get($message, 'message_id') : null,
                );

                return 'updated';
            });
        } catch (QueryException $exception) {
            if (TelegramOksShiftChange::query()->where('interaction_id', $interactionId)->exists()) {
                return 'duplicate';
            }

            throw $exception;
        } catch (StaleOksShiftVersion) {
            return 'stale';
        }

        if ($status === 'updated') {
            $shift->refresh()->load('districts.assignedUser');
            $this->editShiftMessage($shift, $this->mainKeyboard($shift));
        }

        return $status;
    }

    public function isShiftMessageReply(array $message): bool
    {
        if (! isset($message['reply_to_message']['message_id'])) {
            return false;
        }

        return TelegramOksShiftDay::query()
            ->where('telegram_message_id', $message['reply_to_message']['message_id'])
            ->where('chat_id', (string) data_get($message, 'chat.id'))
            ->where('thread_id', data_get($message, 'message_thread_id') === null ? null : (string) data_get($message, 'message_thread_id'))
            ->exists();
    }

    private function resolveDestination(CarbonImmutable $date): ?array
    {
        $weekday = $date->isoWeekday();
        $targets = [];

        foreach (TelegramScheduledMessage::query()->enabled()->get() as $template) {
            if (! in_array($weekday, array_map('intval', $template->weekdays ?? []), true)) {
                continue;
            }

            $chat = $template->telegramChat;
            $topic = $template->telegramTopic;
            if ($chat === null || ! $chat->is_enabled || ($template->telegram_topic_record_id !== null && ($topic === null || ! $topic->is_enabled))) {
                continue;
            }

            if ($topic !== null && (int) $topic->telegram_chat_id !== (int) $chat->id) {
                continue;
            }

            $key = $chat->telegram_chat_id.'|'.($topic?->telegram_thread_id ?? '');
            $targets[$key] = [
                'chat_id' => (string) $chat->telegram_chat_id,
                'thread_id' => $topic?->telegram_thread_id === null ? null : (string) $topic->telegram_thread_id,
            ];
        }

        return count($targets) === 1 ? array_values($targets)[0] : null;
    }

    private function renderMessage(TelegramOksShiftDay $shift, string $suffix = ''): string
    {
        $shift->loadMissing('districts.assignedUser');
        $date = CarbonImmutable::parse($shift->work_date, 'Europe/Rome')->format('d.m.Y');
        $lines = [
            '<b>🌅 TRIS Academy — открытие смены</b>',
            '<b>Дата:</b> '.$date,
            '',
        ];

        foreach (ScheduledControlTypes::DISTRICTS as $key => $label) {
            $district = $shift->districts->firstWhere('district_key', $key);
            $person = $district?->assignedUser?->name;
            $count = $district?->cleanings_count;
            $countLabel = $count === null ? 'Неизвестно' : ($count === 0 ? 'Нет уборок' : (string) $count);
            $lines[] = '• <b>'.e($label).'</b> — дежурный: '.e($person ?: 'Не назначен').'; уборок: '.e($countLabel);
        }

        if ($shift->count_input_district_key !== null) {
            $districtName = ScheduledControlTypes::DISTRICTS[$shift->count_input_district_key] ?? 'район';
            $lines[] = '';
            $lines[] = '<i>Ответьте на это сообщение для '.$districtName.': числом или «Неизвестно».</i>';
        }

        return implode("\n", $lines).$suffix;
    }

    private function mainKeyboard(TelegramOksShiftDay $shift): array
    {
        $rows = [];
        foreach (ScheduledControlTypes::DISTRICTS as $key => $label) {
            $district = $shift->districts->firstWhere('district_key', $key);
            $rows[] = [
                $this->button(($district?->assigned_user_id === null ? '👤 Назначить ' : '✏️ Изменить ').$label, $this->callbackData($shift, $key, 's')),
                $this->button('🔢 Количество', $this->callbackData($shift, $key, 'c')),
                $this->button('🚫 0 уборок', $this->callbackData($shift, $key, 'z')),
            ];
        }

        return ['inline_keyboard' => $rows];
    }

    private function candidateKeyboard(TelegramOksShiftDay $shift, TelegramOksShiftDistrict $district, int $page): array
    {
        $candidates = User::query()
            ->where('status', 'approved')
            ->where('is_active', true)
            ->whereNotNull('telegram_id')
            ->where('telegram_id', '<>', '')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name']);

        $lastPage = max(0, (int) ceil($candidates->count() / self::PICKER_PAGE_SIZE) - 1);
        $page = min($page, $lastPage);
        $rows = $candidates->slice($page * self::PICKER_PAGE_SIZE, self::PICKER_PAGE_SIZE)
            ->map(fn (User $candidate): array => [$this->button(
                (string) $candidate->name,
                $this->callbackData($shift, $district->district_key, 'p', (string) $candidate->id),
            )])->values()->all();

        if ($page > 0) {
            $rows[] = [$this->button('⬅️ Предыдущие', $this->callbackData($shift, $district->district_key, 'n', (string) ($page - 1)))];
        }
        if ($page < $lastPage) {
            $rows[] = [$this->button('Следующие ➡️', $this->callbackData($shift, $district->district_key, 'n', (string) ($page + 1)))];
        }
        $rows[] = [$this->button('↩️ К районам', $this->callbackData($shift, $district->district_key, 'b'))];

        return ['inline_keyboard' => $rows];
    }

    private function editShiftMessage(TelegramOksShiftDay $shift, array $keyboard, string $suffix = ''): bool
    {
        if ($shift->telegram_message_id === null) {
            return false;
        }

        return $this->telegram->editMessage(
            $shift->chat_id,
            $shift->telegram_message_id,
            [],
            $this->renderMessage($shift, $suffix),
            $keyboard,
            forceLegacy: true,
        );
    }

    private function callbackData(TelegramOksShiftDay $shift, string $district, string $action, string $argument = '-'): string
    {
        $shortCode = array_search($district, self::DISTRICT_CODES, true);

        return sprintf('oks1:%s:%s:%s:%s:%d', CarbonImmutable::parse($shift->work_date)->format('Ymd'), $shortCode, $action, $argument, $shift->version);
    }

    private function parseCallback(string $data): ?array
    {
        if (preg_match('/^oks1:(\d{8}):(la|lo|ce|na|co):(s|p|z|c|b|n):([^:]{1,64}):(\d+)$/', $data, $matches) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Ymd', $matches[1], 'Europe/Rome');
        if ($date === false || $date->format('Ymd') !== $matches[1]) {
            return null;
        }

        return [
            'date' => $date->toDateString(),
            'district' => self::DISTRICT_CODES[$matches[2]],
            'action' => $matches[3],
            'argument' => $matches[4],
            'version' => (int) $matches[5],
        ];
    }

    private function activeApprovedUser(mixed $telegramId): ?User
    {
        if (! is_string($telegramId) && ! is_int($telegramId)) {
            return null;
        }

        return User::query()
            ->where('telegram_id', (string) $telegramId)
            ->where('status', 'approved')
            ->where('is_active', true)
            ->first();
    }

    private function messageMatchesShift(array $message, TelegramOksShiftDay $shift): bool
    {
        return (string) data_get($message, 'chat.id') === (string) $shift->chat_id
            && (int) data_get($message, 'message_id') === (int) $shift->telegram_message_id
            && ($message['message_thread_id'] ?? null) === ($shift->thread_id === null ? null : (int) $shift->thread_id);
    }

    private function advanceVersion(TelegramOksShiftDay $shift, int $expectedVersion): void
    {
        $updated = TelegramOksShiftDay::query()
            ->whereKey($shift->id)
            ->where('version', $expectedVersion)
            ->update(['version' => DB::raw('version + 1'), 'updated_at' => now()]);

        if ($updated !== 1) {
            throw new StaleOksShiftVersion('The OКС shift changed before this action could be saved.');
        }

        $shift->version = $expectedVersion + 1;
    }

    private function recordChange(
        TelegramOksShiftDistrict $district,
        string $event,
        ?int $previousAssigned,
        ?int $assigned,
        ?int $previousCount,
        ?int $count,
        int $actorId,
        ?string $interactionId,
        ?int $sourceMessageId,
    ): void {
        $district->changes()->create([
            'event' => $event,
            'previous_assigned_user_id' => $previousAssigned,
            'assigned_user_id' => $assigned,
            'previous_cleanings_count' => $previousCount,
            'cleanings_count' => $count,
            'actor_user_id' => $actorId,
            'interaction_id' => $interactionId,
            'source_telegram_message_id' => $sourceMessageId,
        ]);
    }

    private function messageInteractionId(array $message): string
    {
        return 'tgmsg:'.(string) data_get($message, 'chat.id').':'.(string) data_get($message, 'message_id');
    }

    private function button(string $text, string $callbackData): array
    {
        return ['text' => mb_substr($text, 0, 64), 'callback_data' => $callbackData];
    }

    private function enabled(): bool
    {
        return (bool) config('services.telegram.oks_shift_assignments_enabled', false);
    }
}
