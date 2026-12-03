<?php

namespace App\Http\Controllers;

use App\Models\TelegramScheduledMessageDelivery;
use App\Services\Telegram\OksControlSchedule;
use App\Services\Telegram\ScheduledControlTypes;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramOksControlCards;
use App\Services\Telegram\TelegramOksRichCard;
use App\Services\Telegram\TelegramShiftOpening;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TelegramOksCardController extends Controller
{
    public function __construct(
        private readonly TelegramOksControlCards $cards,
        private readonly TelegramShiftOpening $opening,
    ) {}

    public function today(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $day = CarbonImmutable::now('Europe/Rome')->startOfDay();
        $cards = TelegramScheduledMessageDelivery::query()
            ->where('control_type', ScheduledControlTypes::SHIFT_OPENING)
            ->where('bot_type', 'work')->where('status', 'sent')
            ->where('scheduled_for', '>=', $day->format('Y-m-d H:i:s'))
            ->where('scheduled_for', '<', $day->addDay()->format('Y-m-d H:i:s'))
            ->get()
            ->filter(fn (TelegramScheduledMessageDelivery $card): bool => TelegramOksRichCard::enabled($card)
                && $this->opening->canMark($card, $request->user()));

        abort_if($cards->isEmpty(), 404, 'Открытие сегодняшней смены не найдено.');
        abort_unless($cards->count() === 1, 409, 'Найдено несколько открытий смены. Откройте нужную карточку.');

        return redirect()->route('oks.card.show', $cards->first());
    }

    public function show(Request $request, string $delivery, ?string $district = null): View|RedirectResponse
    {
        $card = $this->findCard($delivery);
        $districts = $this->districts($request, $card);
        if ($district === null && count($districts) === 1) {
            return redirect()->route('oks.card.show', [$card, array_key_first($districts)]);
        }
        abort_unless($district === null || isset($districts[$district]), 403);

        return $this->page($card, $districts, $district, allowOpeningCorrection: $request->user()->role === 'admin');
    }

    public function store(Request $request, string $delivery, string $district, TelegramBotService $telegram): View
    {
        $card = $this->findCard($delivery);
        $districts = $this->districts($request, $card);
        if ($card->control_type === ScheduledControlTypes::SHIFT_OPENING) {
            abort_unless(isset(ScheduledControlTypes::DISTRICTS[$district]), 403);
            $admin = $request->user()->role === 'admin';
            $validated = $request->validate([
                'answers.opening.choice' => ['required', Rule::in(['yes', 'no'])],
                'answers.opening.version' => $admin ? ['required', 'integer', 'min:0'] : ['prohibited'],
            ]);
            $revision = $admin ? (int) $validated['answers']['opening']['version'] : null;
            [$saved, $synced] = $this->opening->mark($card, $district, $request->user(),
                $validated['answers']['opening']['choice'], $telegram, expectedRevision: $revision);
            $card->refresh();

            return $this->page($card, $this->districts($request, $card), $district,
                $saved ? ($revision > 0 ? 'Отметка исправлена.' : 'Отметка сохранена.') : 'Район уже отмечен.', $synced,
                allowOpeningCorrection: $admin);
        }

        abort_unless(isset($districts[$district]), 403);
        $questions = $this->cards->formQuestions($card, $district);
        $rules = ['answers' => ['required', 'array:'.implode(',', array_keys($questions))]];
        foreach ($questions as $key => $question) {
            $field = 'answers.'.$key;
            $rules[$field.'.choice'] = ['required', Rule::in(array_keys($question['options']))];
            $rules[$field.'.version'] = ['required', 'integer', 'min:0'];
            $rules[$field.'.note'] = ['required_if:'.$field.'.choice,note', 'nullable', 'string', 'max:420'];
        }
        $validated = $request->validate($rules);
        $synced = $this->cards->saveChecklist($card, $district, $request->user(), $validated['answers']);

        return $this->page($card, $districts, $district, 'Ответ сохранён.', $synced);
    }

    private function findCard(string $id): TelegramScheduledMessageDelivery
    {
        $card = TelegramScheduledMessageDelivery::query()->withOksTests()->findOrFail($id);
        abort_unless(TelegramOksRichCard::enabled($card), 404);

        return $card;
    }

    private function districts(Request $request, TelegramScheduledMessageDelivery $card): array
    {
        if ($card->control_type === ScheduledControlTypes::SHIFT_OPENING) {
            abort_unless($this->opening->canMark($card, $request->user()), 403);

            if ($request->user()->role === 'admin') {
                $choices = $card->sequence_context['opening_draft'] ?? [];

                return collect(ScheduledControlTypes::DISTRICTS)->map(function (string $name, string $key) use ($choices): string {
                    return $name.' · '.match (true) {
                        ! array_key_exists($key, $choices) => 'Не отмечен',
                        $choices[$key] > 0 => 'Есть уборки',
                        default => 'Нет уборок',
                    };
                })->all();
            }

            return $this->opening->remainingDistricts($card);
        }

        $districts = $this->cards->districtsFor($card, $request->user());
        abort_if($districts === [], 403, 'У тебя нет назначенных районов для этого контроля.');

        return $districts;
    }

    private function page(TelegramScheduledMessageDelivery $card, array $districts, ?string $district, ?string $result = null, ?bool $synced = null, bool $allowOpeningCorrection = false): View
    {
        $opening = $card->control_type === ScheduledControlTypes::SHIFT_OPENING;
        $choice = $opening && $district !== null ? ($card->sequence_context['opening_draft'][$district] ?? null) : null;
        $questions = match (true) {
            $district === null || $result !== null => [],
            $opening => ['opening' => [
                'title' => 'Есть уборки в этом районе?',
                'options' => ['yes' => 'Есть', 'no' => 'Нет уборок'],
                'selected' => $allowOpeningCorrection && $choice !== null ? ($choice > 0 ? 'yes' : 'no') : null,
                ...($allowOpeningCorrection ? ['version' => $this->opening->districtRevision($card, $district)] : []),
            ]],
            default => $this->cards->formQuestions($card, $district),
        };

        return view('telegram.oks-card', [
            'card' => $card,
            'title' => $opening ? 'Открытие смены' : OksControlSchedule::LABELS[$card->control_type],
            'districts' => $districts,
            'district' => $district,
            'districtName' => ScheduledControlTypes::DISTRICTS[$district] ?? null,
            'questions' => $questions,
            'priorReason' => $opening || $district === null || $result !== null ? null : $this->cards->priorReason($card, $district),
            'result' => $result,
            'synced' => $synced,
            'canChooseAnother' => array_diff_key($districts, $district === null ? [] : [$district => true]) !== [],
        ]);
    }
}
