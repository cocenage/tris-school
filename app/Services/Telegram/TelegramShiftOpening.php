<?php

namespace App\Services\Telegram;

use App\Jobs\RefreshTelegramOksOpening;
use App\Jobs\RefreshTelegramOksCard;
use App\Models\ShiftDuty;
use App\Models\TelegramScheduledMessageDelivery;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TelegramShiftOpening
{
    public function __construct(private readonly TelegramRichMessageBuilder $richMessages) {}

    public function payload(TelegramScheduledMessageDelivery $delivery, ?string $district = null, int $page = 0): array
    {
        $context = $delivery->sequence_context ?? [];
        $draft = $context['opening_draft'] ?? [];
        if ($context['opening_quick'] ?? false) {
            return $this->quickPayload($delivery, $draft);
        }
        $confirmed = isset($context['opening_confirmed_by']);
        $names = User::query()->whereKey(array_filter($draft))->pluck('name', 'id');
        $title = 'ОКС · Открытие смены';
        $date = $this->day($delivery)->format('d.m.Y').' · Europe/Rome';
        $instruction = $confirmed
            ? 'Назначения сохранены.'
            : 'Выберите район и дежурного или отметьте «Нет уборок». Затем сохраните назначения.';
        $summary = [];
        $keyboard = [];
        $prefix = 'oks:'.$delivery->id.':';

        foreach (ScheduledControlTypes::DISTRICTS as $key => $label) {
            $choice = $draft[$key] ?? null;
            $status = match (true) {
                $choice === null => 'Не выбрано',
                $choice === 0 => 'Нет уборок',
                default => $names->get($choice) ?? 'Назначенный сотрудник недоступен',
            };
            $summary[] = $label.' — '.$status;
            if (! $confirmed && $district === null) {
                $keyboard[] = [['text' => ($choice === null ? '▫️ ' : '✓ ').$label, 'callback_data' => $prefix.'pick:'.$key.':0']];
            }
        }

        if (! $confirmed && $district !== null) {
            $instruction .= ' Район — '.ScheduledControlTypes::DISTRICTS[$district].'.';
            $users = $this->eligibleUsers()->orderBy('name')->orderBy('id')->offset($page * 8)->limit(9)->get(['id', 'name']);
            foreach ($users->take(8) as $user) {
                $keyboard[] = [['text' => Str::limit($user->name ?: 'Сотрудник #'.$user->id, 55), 'callback_data' => $prefix.'set:'.$district.':'.$user->id]];
            }
            $navigation = [];
            if ($page > 0) {
                $navigation[] = ['text' => '‹', 'callback_data' => $prefix.'pick:'.$district.':'.($page - 1)];
            }
            if ($users->count() > 8) {
                $navigation[] = ['text' => '›', 'callback_data' => $prefix.'pick:'.$district.':'.($page + 1)];
            }
            if ($navigation !== []) {
                $keyboard[] = $navigation;
            }
            $keyboard[] = [['text' => 'Нет уборок', 'callback_data' => $prefix.'set:'.$district.':0']];
            $keyboard[] = [['text' => 'К списку районов', 'callback_data' => $prefix.'nav:0']];
        } elseif (! $confirmed) {
            $keyboard[] = [['text' => 'Сохранить назначения', 'callback_data' => $prefix.'save']];
        }

        return [
            'rich_message' => $this->richMessages->markdownDocument(implode("\n", [
                '# '.$title, $this->richMessages->escapeRichText($date), '',
                $this->richMessages->escapeRichText($instruction), '',
                ...array_map(fn (string $row): string => '- '.$this->richMessages->escapeRichText($row), $summary),
            ])),
            'fallback_html' => implode("\n", ['<b>'.$title.'</b>', e($date), '', e($instruction), '', ...array_map(fn (string $row): string => '• '.e($row), $summary)]),
            'reply_markup' => ['inline_keyboard' => $keyboard],
        ];
    }

    public function answer(array $callback, TelegramBotService $telegram): string
    {
        $data = $callback['data'] ?? null;
        if (is_string($data) && preg_match('/^oks:(\d+):quick:([a-z]+):(yes|no|release:\d+|accept:\d+)$/D', $data, $quick)) {
            return $this->quickAnswer($callback, $quick, $telegram);
        }
        $message = $callback['message'] ?? [];
        if (! is_string($data) || ! preg_match('/^oks:(\d+):(nav:0|save|pick:([a-z]+):(\d{1,3})|set:([a-z]+):(\d+))$/D', $data, $parts)
            || ! is_numeric(data_get($callback, 'from.id')) || data_get($callback, 'from.is_bot', false)
            || ! is_numeric(data_get($message, 'chat.id')) || ! is_numeric(data_get($message, 'message_id'))
            || ! is_numeric(data_get($message, 'message_thread_id'))) {
            return 'Кнопка недоступна.';
        }

        $admin = $this->eligibleUsers()->where('role', 'admin')->where('telegram_id', (string) data_get($callback, 'from.id'))->first();
        if ($admin === null) {
            return 'Назначения сохраняет администратор.';
        }

        $delivery = TelegramScheduledMessageDelivery::query()->whereKey((int) $parts[1])
            ->where('control_type', ScheduledControlTypes::SHIFT_OPENING)->where('bot_type', 'work')->where('status', 'sent')
            ->where('chat_id', (string) data_get($message, 'chat.id'))->where('message_thread_id', (string) $message['message_thread_id'])
            ->where('telegram_message_id', (int) $message['message_id'])->first();

        if ($delivery === null || ! $this->day($delivery)->isToday()) {
            return 'Открытие этой смены недоступно.';
        }

        $district = $parts[5] ?? $parts[3] ?? '';
        if ($district !== '' && ! array_key_exists($district, ScheduledControlTypes::DISTRICTS)) {
            return 'Неизвестный район.';
        }

        return Cache::lock('oks-opening:'.$delivery->id, 30)->block(3, function () use ($delivery, $parts, $district, $admin, $telegram): string {
            $delivery->refresh();
            $context = $delivery->sequence_context ?? [];
            $action = $parts[2];
            $draft = $context['opening_draft'] ?? [];
            if (! isset($context['opening_confirmed_by'])) {
                if ($action === 'save') {
                    if (array_diff_key(ScheduledControlTypes::DISTRICTS, $draft) !== []) {
                        return 'Выберите дежурного или «Нет уборок» для каждого района.';
                    }
                    $actives = array_filter($draft);
                    if ($this->eligibleUsers()->whereKey(array_unique($actives))->count() !== count(array_unique($actives))) {
                        return 'Один из назначенных сотрудников недоступен. Проверьте выбор.';
                    }
                    DB::transaction(function () use ($delivery, $admin, $context, $draft, $actives): void {
                        $day = $this->day($delivery)->toDateString();
                        ShiftDuty::query()->where('date', $day)->whereIn('district_key', array_keys(array_diff_key($draft, $actives)))->delete();
                        foreach ($actives as $key => $userId) {
                            ShiftDuty::query()->updateOrCreate(['date' => $day, 'district_key' => $key], ['user_id' => $userId]);
                        }
                        $delivery->update(['sequence_context' => [
                            ...$context, 'opening_confirmed_by' => $admin->id, 'opening_active_districts' => array_keys($actives),
                        ]]);
                    });
                } elseif (isset($parts[6])) {
                    $id = (int) $parts[6];
                    if ($id !== 0 && ! $this->eligibleUsers()->whereKey($id)->exists()) {
                        return 'Сотрудник недоступен. Откройте список ещё раз.';
                    }
                    $draft[$district] = $id;
                    $delivery->update(['sequence_context' => [...$context, 'opening_draft' => $draft]]);
                }
            }

            $payload = str_starts_with($action, 'pick:')
                ? $this->payload($delivery, $district, (int) $parts[4])
                : $this->payload($delivery);
            try {
                $updated = $telegram->editMessage((string) $delivery->chat_id, $delivery->telegram_message_id,
                    $payload['rich_message'], $payload['fallback_html'], $payload['reply_markup'], forceLegacy: true);
            } catch (Throwable) {
                $updated = false;
            }

            if ($updated) {
                return 'ОКС обновлён.';
            }

            return $action === 'save' || isset($parts[6])
                ? 'Данные сохранены. Карточка пока не обновилась.'
                : 'Не удалось обновить карточку. Нажмите ещё раз.';
        });
    }

    public function assignmentsFor(TelegramScheduledMessageDelivery $delivery): ?array
    {
        $date = $this->day($delivery);
        $opening = TelegramScheduledMessageDelivery::query()
            ->where('control_type', ScheduledControlTypes::SHIFT_OPENING)
            ->where('status', 'sent')->where('chat_id', $delivery->chat_id)->where('message_thread_id', $delivery->message_thread_id)
            ->where('scheduled_for', '>=', $date->format('Y-m-d H:i:s'))
            ->where('scheduled_for', '<', $date->addDay()->format('Y-m-d H:i:s'))
            ->where('scheduled_for', '<', $delivery->getRawOriginal('scheduled_for'))
            ->orderBy('scheduled_for')->orderBy('id')->first();
        $context = $opening?->sequence_context ?? [];

        return ($context['opening_quick'] ?? false) || isset($context['opening_confirmed_by'])
            ? array_filter($context['opening_draft'] ?? []) : null;
    }

    private function quickPayload(TelegramScheduledMessageDelivery $delivery, array $choices): array
    {
        $names = User::query()->whereKey(array_values(array_filter($choices)))->pluck('name', 'id');
        $handoffs = $delivery->sequence_context['opening_handoffs'] ?? [];
        if (TelegramOksRichCard::enabled($delivery)) {
            $rows = [];
            $sections = [];
            foreach (ScheduledControlTypes::DISTRICTS as $key => $name) {
                $choice = $choices[$key] ?? null;
                $rows[] = [
                    'name' => $name,
                    'status' => match ($choice) {
                        null => 'Ждём отметку',
                        0 => 'Нет уборок',
                        default => 'Есть уборки · '.($names->get($choice) ?: 'Дежурный'),
                    },
                    'icon' => ($handoffs[$key]['pending'] ?? false) ? '🟠' : ($choice ? '✅' : '▫️'),
                    'notes' => ($handoffs[$key]['pending'] ?? false) ? ['Ищем замену · текущий дежурный до принятия'] : [],
                ];
                if ($choice === null) {
                    $prefix = 'oks:'.$delivery->id.':quick:'.$key.':';
                    $sections[] = ['name' => $name, 'questions' => [['buttons' => [
                        ['text' => 'Есть уборки', 'callback_data' => $prefix.'yes'],
                        ['text' => 'Нет уборок', 'callback_data' => $prefix.'no'],
                    ]]]];
                } elseif ($choice) {
                    $sections[] = ['name' => $name, 'questions' => [['buttons' => [$this->handoffButton($delivery, $key, $handoffs[$key] ?? [])]]]];
                }
            }

            $editUrl = TelegramOksRichCard::miniAppUrl('oks_card_'.$delivery->id);
            if ($choices !== [] && $editUrl !== null) {
                $sections[] = ['name' => 'Исправление отметки', 'questions' => [['buttons' => [
                    ['text' => 'Изменить ответ', 'url' => $editUrl],
                ]]]];
            }

            $payload = app(TelegramOksRichCard::class)->render($delivery, 'Открытие смены', $rows,
                $this->remainingDistricts($delivery) === [] ? 'Изменить ответ' : 'Отметить районы / дежурство', $sections);
            foreach ($choices as $key => $choice) {
                if ($choice && isset(ScheduledControlTypes::DISTRICTS[$key])) {
                    $button = $this->handoffButton($delivery, $key, $handoffs[$key] ?? []);
                    $button['text'] = ScheduledControlTypes::DISTRICTS[$key].' · '.$button['text'];
                    $payload['reply_markup']['inline_keyboard'][] = [$button];
                }
            }
            $payload['render_hash'] = hash('sha256', serialize([$payload['rich_message'], $payload['fallback_html'], $payload['reply_markup']]));

            return $payload;
        }
        $lines = ['<b>ОКС · Открытие смены</b>', $this->day($delivery)->format('d.m.Y').' · Europe/Rome', '', 'Есть уборки в вашем районе?'];
        if ($delivery->isOksTest()) {
            array_unshift($lines, '<b>ТЕСТ ОКС · Открытие</b>', '');
        }
        $keyboard = [];
        foreach (ScheduledControlTypes::DISTRICTS as $key => $label) {
            $choice = $choices[$key] ?? null;
            $status = match ($choice) {
                null => 'Ждём отметку',
                0 => 'Нет уборок',
                default => 'Есть · '.($names->get($choice) ?: 'Дежурный'),
            };
            $lines[] = e($label.' — '.$status.(($handoffs[$key]['pending'] ?? false) ? ' · Ищем замену' : ''));
            if ($choice === null) {
                $prefix = 'oks:'.$delivery->id.':quick:'.$key.':';
                $keyboard[] = [
                    ['text' => $label.' · Есть', 'callback_data' => $prefix.'yes'],
                    ['text' => $label.' · Нет', 'callback_data' => $prefix.'no'],
                ];
            } elseif ($choice) {
                $button = $this->handoffButton($delivery, $key, $handoffs[$key] ?? []);
                $button['text'] = $label.' · '.$button['text'];
                $keyboard[] = [$button];
            }
        }

        return ['rich_message' => [], 'fallback_html' => implode("\n", $lines), 'reply_markup' => ['inline_keyboard' => $keyboard]];
    }

    public function canMark(TelegramScheduledMessageDelivery $delivery, User $user): bool
    {
        return $user->is_active && $user->status === 'approved' && filled($user->telegram_id)
            && in_array($user->role, ['admin', 'supervisor'], true)
            && $delivery->control_type === ScheduledControlTypes::SHIFT_OPENING && $delivery->bot_type === 'work'
            && ($delivery->status === 'sent' || $delivery->isOksTest()) && filled($delivery->telegram_message_id)
            && ($delivery->sequence_context['opening_quick'] ?? false) && $this->day($delivery)->isToday();
    }

    public function remainingDistricts(TelegramScheduledMessageDelivery $delivery): array
    {
        return array_diff_key(ScheduledControlTypes::DISTRICTS, $delivery->sequence_context['opening_draft'] ?? []);
    }

    public function answerVersion(TelegramScheduledMessageDelivery $delivery, string $district): int
    {
        $context = $delivery->sequence_context ?? [];
        if (! array_key_exists($district, $context['opening_draft'] ?? [])) {
            return 0;
        }

        return (int) ($context['opening_versions'][$district] ?? 1);
    }

    public function canCorrect(TelegramScheduledMessageDelivery $delivery, string $district, User $actor): bool
    {
        if (! $this->canMark($delivery, $actor) || ! isset(ScheduledControlTypes::DISTRICTS[$district])) {
            return false;
        }
        $context = $delivery->sequence_context ?? [];
        $choices = $context['opening_draft'] ?? [];
        if (! array_key_exists($district, $choices)) {
            return false;
        }
        // Old negative answers did not store their author. Only an admin may correct those.
        $owner = $context['opening_authors'][$district] ?? ($choices[$district] ?: null);

        return $actor->role === 'admin' || (int) $owner === (int) $actor->id;
    }

    public function editableDistricts(TelegramScheduledMessageDelivery $delivery, User $actor): array
    {
        if (! $this->canMark($delivery, $actor)) {
            return [];
        }

        return array_filter(ScheduledControlTypes::DISTRICTS, fn (string $district): bool =>
            $this->answerVersion($delivery, $district) === 0 || $this->canCorrect($delivery, $district, $actor),
            ARRAY_FILTER_USE_KEY);
    }

    /** @return array{bool, bool} */
    public function correct(TelegramScheduledMessageDelivery $delivery, string $district, User $actor, string $action, int $version, TelegramBotService $telegram): array
    {
        abort_unless(isset(ScheduledControlTypes::DISTRICTS[$district]) && in_array($action, ['yes', 'no'], true), 422);

        $saved = Cache::lock('oks-opening:'.$delivery->id, 30)->block(3, function () use ($delivery, $district, $actor, $action, $version): bool {
            return DB::transaction(function () use ($delivery, $district, $actor, $action, $version): bool {
                $current = TelegramScheduledMessageDelivery::query()->withOksTests()->lockForUpdate()->findOrFail($delivery->id);
                abort_unless($this->canCorrect($current, $district, $actor), 403);
                abort_if($this->answerVersion($current, $district) !== $version, 409, 'Ответ уже изменился. Откройте форму заново.');
                $context = $current->sequence_context;
                $old = (int) $context['opening_draft'][$district];
                if (($old !== 0) === ($action === 'yes')) {
                    return false;
                }

                $new = $action === 'yes' ? (int) $actor->id : 0;
                if (! $current->isOksTest()) {
                    $date = $this->day($current)->toDateString();
                    if ($new !== 0) {
                        ShiftDuty::query()->updateOrCreate(['date' => $date, 'district_key' => $district], ['user_id' => $new]);
                    } else {
                        ShiftDuty::query()->where('date', $date)->where('district_key', $district)->delete();
                    }
                }
                $context['opening_history'][] = [
                    'district' => $district, 'old' => $old, 'new' => $new,
                    'previous_author_id' => $context['opening_authors'][$district] ?? ($old ?: null),
                    'actor_id' => (int) $actor->id, 'changed_at' => now()->toIso8601String(),
                    'version' => $version + 1,
                ];
                $context['opening_draft'][$district] = $new;
                $context['opening_authors'][$district] = (int) $actor->id;
                $context['opening_versions'][$district] = $version + 1;
                $current->update(['sequence_context' => $context]);

                return true;
            });
        });

        $edited = false;
        try {
            $edited = $this->syncQuick($delivery, $telegram);
        } catch (Throwable $exception) {
            Log::warning('OKS correction saved but opening sync failed.', [
                'delivery_id' => $delivery->id, 'exception' => class_basename($exception),
            ]);
        }

        try {
            if (config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
                if ($saved || ! $edited) {
                    RefreshTelegramOksOpening::dispatch((int) $delivery->id);
                }
            } elseif ($saved) {
                $this->reconcileCorrectedCards($delivery);
            }
        } catch (Throwable $exception) {
            Log::warning('OKS correction saved but refresh could not be completed.', [
                'delivery_id' => $delivery->id, 'exception' => class_basename($exception),
            ]);
        }

        return [$saved, $edited];
    }

    /**
     * Add newly opened districts to published current-day OKS cards.
     * Never delete past answers, reassign answered districts, reopen skipped
     * deliveries, or resend messages with uncertain delivery status.
     */
    public function reconcileCorrectedCards(TelegramScheduledMessageDelivery $opening): void
    {
        $opening->refresh();
        if ($opening->isOksTest() || $opening->control_type !== ScheduledControlTypes::SHIFT_OPENING
            || $opening->status !== 'sent' || ! $this->day($opening)->isToday()
            || empty($opening->sequence_context['opening_history'])) {
            return;
        }

        $refreshIds = Cache::lock('oks-opening:'.$opening->id, 30)->block(3, function () use ($opening): array {
            $opening->refresh();
            $context = $opening->sequence_context ?? [];
            $corrected = array_filter($context['opening_draft'] ?? [], fn ($id, $district): bool =>
                (int) $id > 0 && collect($context['opening_history'] ?? [])->contains(
                    fn (array $entry): bool => $entry['district'] === $district && (int) $entry['old'] === 0 && (int) $entry['new'] > 0
                ), ARRAY_FILTER_USE_BOTH);
            if ($corrected === []) {
                return [];
            }

            $deliveries = TelegramScheduledMessageDelivery::query()
                ->where('bot_type', 'work')->where('status', 'sent')
                ->where('chat_id', $opening->chat_id)->where('message_thread_id', $opening->message_thread_id)
                ->whereIn('control_type', array_keys(OksControlSchedule::LABELS))
                ->whereNotNull('telegram_message_id')
                ->where('scheduled_for', '>', $opening->getRawOriginal('scheduled_for'))
                ->where('scheduled_for', '<', $this->day($opening)->addDay()->format('Y-m-d H:i:s'))
                ->orderBy('id')->get();
            $ids = [];

            foreach ($deliveries as $delivery) {
                $changed = Cache::lock('scheduled_control_delivery:'.$delivery->id, 15)->block(3,
                    function () use ($delivery, $opening, $corrected): bool {
                        return DB::transaction(function () use ($delivery, $opening, $corrected): bool {
                            $card = TelegramScheduledMessageDelivery::query()->lockForUpdate()->findOrFail($delivery->id);
                            $context = $card->sequence_context ?? [];
                            if ($card->status !== 'sent' || ! is_array($context['oks_assignments'] ?? null)
                                || isset($context['eligible_districts'])) {
                                return false;
                            }

                            $live = $this->assignmentsFor($card) ?? [];
                            $changed = false;
                            $refresh = false;
                            foreach ($corrected as $district => $userId) {
                                if ((int) ($live[$district] ?? 0) !== (int) $userId) {
                                    continue;
                                }
                                if (array_key_exists($district, $context['oks_assignments'])) {
                                    $refresh = $refresh || (
                                        (int) ($context['opening_correction_added'][$district]['opening_id'] ?? 0) === (int) $opening->id
                                        && (int) $context['oks_assignments'][$district] === (int) $userId
                                    );
                                    continue;
                                }
                                if ($card->responses()->where('district_key', $district)->exists()) {
                                    continue;
                                }
                                $context['oks_assignments'][$district] = $userId;
                                $context['opening_correction_added'][$district] = [
                                    'opening_id' => $opening->id,
                                    'version' => $this->answerVersion($opening, $district),
                                ];
                                $changed = true;
                            }
                            if ($changed) {
                                $card->update(['sequence_context' => $context]);
                            }

                            return $changed || $refresh;
                        });
                    });
                if ($changed) {
                    $ids[] = (int) $delivery->id;
                }
            }

            return $ids;
        });

        foreach ($refreshIds as $id) {
            $card = TelegramScheduledMessageDelivery::query()->findOrFail($id);
            if ($card->render_hash !== app(TelegramOksControlCards::class)->payload($card)['render_hash']) {
                RefreshTelegramOksCard::dispatch($id);
            }
        }
    }

    private function quickAnswer(array $callback, array $parts, TelegramBotService $telegram): string
    {
        [, $id, $district, $action] = $parts;
        if (! isset(ScheduledControlTypes::DISTRICTS[$district]) || data_get($callback, 'from.is_bot', false)) {
            return 'Кнопка недоступна.';
        }
        $actor = $this->eligibleUsers()->whereIn('role', ['admin', 'supervisor'])
            ->where('telegram_id', (string) data_get($callback, 'from.id'))->first();
        $delivery = TelegramScheduledMessageDelivery::query()->withOksTests()->whereKey($id)
            ->where('control_type', ScheduledControlTypes::SHIFT_OPENING)->where('bot_type', 'work')
            ->whereIn('status', ['sent', TelegramScheduledMessageDelivery::OKS_TEST])
            ->where('chat_id', (string) data_get($callback, 'message.chat.id'))
            ->where('message_thread_id', (string) data_get($callback, 'message.message_thread_id'))
            ->where('telegram_message_id', (int) data_get($callback, 'message.message_id'))->first();
        if ($actor === null || $delivery === null || ! $this->canMark($delivery, $actor)) {
            return 'Открытие этой смены недоступно.';
        }
        if (str_contains($action, ':')) {
            [$operation, $version] = explode(':', $action, 2);
            $result = $this->handoff($delivery, $district, $actor, $operation, (int) $version);
            if ($result !== null) {
                return $result;
            }
            $updated = $this->refreshHandoff($delivery, $telegram);

            return ($operation === 'release' ? 'Ищем замену. До принятия вы остаётесь дежурным.' : 'Вы приняли дежурство.').($updated ? '' : ' Карточка пока не обновилась.');
        }
        [$saved, $edited] = $this->mark($delivery, $district, $actor, $action, $telegram, deferSync: true);

        return $edited ? ($saved ? 'Отметка сохранена.' : 'Район уже отмечен.') : 'Отметка сохранена. Карточка пока не обновилась.';
    }

    private function handoffButton(TelegramScheduledMessageDelivery $delivery, string $district, array $state): array
    {
        $pending = $state['pending'] ?? false;

        return [
            'text' => $pending ? 'Принять дежурство' : 'Отказаться от дежурства',
            'callback_data' => 'oks:'.$delivery->id.':quick:'.$district.':'.($pending ? 'accept' : 'release').':'.(int) ($state['version'] ?? 0),
        ];
    }

    /** A release is a request for replacement; ownership changes only when accepted. */
    public function handoff(TelegramScheduledMessageDelivery $delivery, string $district, User $actor, string $operation, int $version): ?string
    {
        return Cache::lock('oks-opening:'.$delivery->id, 30)->block(3, fn () => DB::transaction(function () use ($delivery, $district, $actor, $operation, $version): ?string {
            $current = TelegramScheduledMessageDelivery::query()->withOksTests()->lockForUpdate()->findOrFail($delivery->id);
            if (! $this->canMark($current, $actor) || ! isset(ScheduledControlTypes::DISTRICTS[$district])) {
                return 'Дежурство недоступно.';
            }
            $context = $current->sequence_context;
            $owner = (int) ($context['opening_draft'][$district] ?? 0);
            $state = $context['opening_handoffs'][$district] ?? [];
            $pending = $state['pending'] ?? false;
            if ($owner === 0 || (int) ($state['version'] ?? 0) !== $version) {
                return 'Дежурство уже изменилось.';
            }
            if ($operation === 'release' && ! $pending && $owner === (int) $actor->id) {
                $state['pending'] = true;
            } elseif ($operation === 'accept' && $pending && $owner !== (int) $actor->id) {
                $this->applyDuty($current, $context, $district, $actor);
                $state['pending'] = false;
            } else {
                return 'Действие недоступно для вас.';
            }
            $state['version'] = $version + 1;
            $state['history'][] = ['action' => $operation, 'from' => $owner, 'actor' => $actor->id, 'at' => CarbonImmutable::now('Europe/Rome')->toIso8601String()];
            $context['opening_handoffs'][$district] = $state;
            $current->update(['sequence_context' => $context]);

            return null;
        }));
    }

    /** Explicit operator reassignment, restricted to an already active district of today's opening. */
    public function reassignToday(TelegramScheduledMessageDelivery $delivery, array $districts, User $target): void
    {
        Cache::lock('oks-opening:'.$delivery->id, 30)->block(3, fn () => DB::transaction(function () use ($delivery, $districts, $target): void {
            $current = TelegramScheduledMessageDelivery::query()->lockForUpdate()->findOrFail($delivery->id);
            abort_unless($this->canMark($current, $target) && ! $current->isOksTest(), 422, 'Invalid opening or replacement.');
            $context = $current->sequence_context;
            foreach (array_unique($districts) as $district) {
                abort_unless(isset(ScheduledControlTypes::DISTRICTS[$district]) && (int) ($context['opening_draft'][$district] ?? 0) > 0, 422, 'District not active: '.$district);
                $old = (int) $context['opening_draft'][$district];
                $state = $context['opening_handoffs'][$district] ?? [];
                $this->applyDuty($current, $context, $district, $target);
                $state['pending'] = false;
                $state['version'] = (int) ($state['version'] ?? 0) + 1;
                $state['history'][] = ['action' => 'operator_reassign', 'from' => $old, 'to' => $target->id, 'at' => CarbonImmutable::now('Europe/Rome')->toIso8601String()];
                $context['opening_handoffs'][$district] = $state;
            }
            $current->update(['sequence_context' => $context]);
        }));
    }

    private function applyDuty(TelegramScheduledMessageDelivery $opening, array &$context, string $district, User $target): void
    {
        $old = (int) $context['opening_draft'][$district];
        $context['opening_draft'][$district] = $target->id;
        if ($opening->isOksTest()) {
            return;
        }
        $date = $this->day($opening);
        ShiftDuty::query()->updateOrCreate(['date' => $date->toDateString(), 'district_key' => $district], ['user_id' => $target->id]);
        // Current OKS cards authorize against their assignment snapshot. Keep historical
        // response rows intact and update only today's modern cards in this opening's topic.
        $cards = TelegramScheduledMessageDelivery::query()
            ->where('bot_type', 'work')->where('chat_id', $opening->chat_id)->where('message_thread_id', $opening->message_thread_id)
            ->where('scheduled_for', '>', $opening->getRawOriginal('scheduled_for'))
            ->where('scheduled_for', '<', $date->addDay()->format('Y-m-d H:i:s'))
            ->whereIn('control_type', array_keys(OksControlSchedule::LABELS))->lockForUpdate()->get();
        foreach ($cards as $card) {
            $cardContext = $card->sequence_context ?? [];
            if ((int) ($cardContext['oks_assignments'][$district] ?? 0) !== $old) {
                continue;
            }
            $cardContext['oks_assignments'][$district] = $target->id;
            $card->update(['sequence_context' => $cardContext]);
        }
    }

    private function refreshHandoff(TelegramScheduledMessageDelivery $delivery, TelegramBotService $telegram): bool
    {
        if (config('services.telegram.work_fast_callbacks_enabled', true)
            && config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
            try {
                RefreshTelegramOksOpening::dispatch((int) $delivery->id);
                return true;
            } catch (Throwable $exception) {
                Log::warning('OKS duty changed but refresh could not be queued.', ['delivery_id' => $delivery->id, 'exception' => class_basename($exception)]);
            }
        }

        return $this->syncQuick($delivery, $telegram);
    }

    /** @return array{bool, bool} */
    public function mark(TelegramScheduledMessageDelivery $delivery, string $district, User $actor, string $action, TelegramBotService $telegram, bool $deferSync = false): array
    {
        abort_unless(isset(ScheduledControlTypes::DISTRICTS[$district]) && in_array($action, ['yes', 'no'], true), 422);

        return Cache::lock('oks-opening:'.$delivery->id, 30)->block(3, function () use ($delivery, $district, $actor, $action, $telegram, $deferSync): array {
            $saved = DB::transaction(function () use ($delivery, $district, $actor, $action): bool {
                $current = TelegramScheduledMessageDelivery::query()->withOksTests()->lockForUpdate()->findOrFail($delivery->id);
                abort_unless($this->canMark($current, $actor), 403);
                $context = $current->sequence_context;
                $choices = $context['opening_draft'] ?? [];
                if (array_key_exists($district, $choices)) {
                    return false;
                }
                if (! $current->isOksTest()) {
                    $date = $this->day($current)->toDateString();
                    if ($action === 'yes') {
                        ShiftDuty::query()->updateOrCreate(['date' => $date, 'district_key' => $district], ['user_id' => $actor->id]);
                    } else {
                        ShiftDuty::query()->where('date', $date)->where('district_key', $district)->delete();
                    }
                }
                $choices[$district] = $action === 'yes' ? $actor->id : 0;
                $context['opening_authors'][$district] = (int) $actor->id;
                $context['opening_versions'][$district] = 1;
                $current->update(['sequence_context' => [...$context, 'opening_draft' => $choices]]);

                return true;
            });

            if ($deferSync && config('services.telegram.work_fast_callbacks_enabled', true)
                && config('queue.connections.'.config('queue.default').'.driver') !== 'sync') {
                try {
                    RefreshTelegramOksOpening::dispatch((int) $delivery->id);

                    return [$saved, true];
                } catch (Throwable $exception) {
                    Log::warning('OKS opening saved but refresh could not be queued.', [
                        'delivery_id' => $delivery->id,
                        'exception' => class_basename($exception),
                    ]);

                    return [$saved, false];
                }
            }

            return [$saved, $this->syncQuick($delivery, $telegram)];
        });
    }

    public function syncQuick(TelegramScheduledMessageDelivery $delivery, TelegramBotService $telegram): bool
    {
        return Cache::lock('telegram_work_control_sync:'.$delivery->id, 30)->block(3, function () use ($delivery, $telegram): bool {
            $payload = $this->payload($delivery->refresh());
            $rich = TelegramOksRichCard::enabled($delivery);
            if ($rich && $delivery->render_hash === $payload['render_hash']) {
                return true;
            }
            try {
                $edited = $telegram->editMessage((string) $delivery->chat_id, $delivery->telegram_message_id, $payload['rich_message'],
                    $payload['fallback_html'], $payload['reply_markup'], forceLegacy: ! $rich, preferRich: $rich, buttonsInRichBody: $rich);
                if ($edited && $rich) {
                    $delivery->update(['render_hash' => $payload['render_hash']]);
                }

                return $edited;
            } catch (Throwable) {
                return false;
            }
        });
    }

    private function eligibleUsers(): Builder
    {
        return User::query()->activeStaff()->whereIn('role', ['admin', 'supervisor', 'cleaner'])->whereNotNull('telegram_id')->where('telegram_id', '!=', '');
    }

    private function day(TelegramScheduledMessageDelivery $delivery): CarbonImmutable
    {
        return CarbonImmutable::parse($delivery->getRawOriginal('scheduled_for'), 'Europe/Rome')->startOfDay();
    }
}
