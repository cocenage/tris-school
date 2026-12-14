<?php

namespace App\Services\Telegram;

use App\Models\TelegramScheduledMessageDelivery;
use Carbon\CarbonImmutable;

/** Read-only, compact operational projection for the authenticated admin widget. */
class TelegramOperationsStatus
{
    public function snapshot(CarbonImmutable $now, ?array $deliverySnapshot = null): array
    {
        $now = $now->setTimezone('Europe/Rome');
        $date = $now->toDateString();
        $journal = $deliverySnapshot ?? app(TelegramDeliveryCenter::class)->snapshot($now);
        $summaries = collect($journal['slots'])->whereIn('type', [
            'morning_digest', 'evening_intelligence', 'calendar', 'scheduled_control_summary',
        ])->filter(fn (array $slot) => $slot['due']->lte($now));
        $bad = ['failed', 'missed', 'skipped', 'uncertain'];
        $summaryProblems = $summaries->filter(fn (array $slot) => in_array($slot['status'], $bad, true)
            || (in_array($slot['status'], ['expected', 'pending'], true)
                && $slot['due']->addMinutes(10)->lt($now)))->count();
        $unknown = ! $journal['journal_available'] || filled($journal['source_error'])
            || $summaries->contains(fn (array $slot) => $slot['status'] === 'unmonitored'
                || (! in_array($slot['status'], ['sent', 'edited', ...$bad], true)
                    && $slot['due']->addMinutes(10)->lt($now)));

        $anchor = app(TelegramScheduledMessageDeliveryService::class)->currentOksAnchor($now);
        $oksProblems = 0;
        $opening = 'not_planned';
        if ($anchor !== null) {
            $rows = TelegramScheduledMessageDelivery::query()
                ->where('scheduled_message_id', $anchor->getKey())
                ->where('scheduled_for', '>=', $date.' 00:00:00')
                ->where('scheduled_for', '<', $now->addDay()->toDateString().' 00:00:00')
                ->where('bot_type', 'work')->get();
            $card = $rows->firstWhere('control_type', ScheduledControlTypes::SHIFT_OPENING);
            $draft = $card?->sequence_context['opening_draft'] ?? [];
            $allMarked = array_diff_key(ScheduledControlTypes::DISTRICTS, $draft) === [];
            $noWork = $allMarked && array_filter($draft) === [];
            $openingTime = (string) config('services.telegram.oks_shift_opening_time');
            if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $openingTime)) {
                $opening = 'unknown';
            } elseif ($now->lt($now->startOfDay()->setTimeFromTimeString($openingTime)->addMinutes(5))) {
                $opening = 'upcoming';
            } else {
                $opening = $card?->status === 'sent' && $allMarked ? 'complete' : 'incomplete';
            }
            $grace = max(5, (int) config('services.telegram.scheduled_delivery_grace_minutes', 5));
            foreach (OksControlSchedule::TIMES as $time => $type) {
                $due = $now->startOfDay()->setTimeFromTimeString($time);
                if ($now->lt($due)) {
                    continue;
                }
                $delivery = $rows->first(fn ($row) => $row->control_type === $type
                    && $row->getRawOriginal('scheduled_for') === $due->format('Y-m-d H:i:s'));
                if ($delivery?->status === 'skipped' && $delivery->failure_reason === 'oks_no_active_districts' && $noWork) {
                    continue;
                }
                if (in_array($delivery?->status, $bad, true)
                    || ($now->gt($due->addMinutes($grace)) && $delivery?->status !== 'sent')) {
                    $oksProblems++;
                }
            }
        } elseif (config('services.telegram.oks_current_controls_enabled')) {
            // Absence of an anchor is not proof of a healthy schedule.
            $opening = 'unknown';
        }

        $polling = app(TelegramPollingHealthMonitor::class)->all();
        $bots = [];
        foreach (['work', 'analytics', 'scheduled'] as $name) {
            $bots[$name] = $polling[$name]['status'] ?? 'unknown';
        }
        $critical = $summaryProblems > 0 || $oksProblems > 0 || $opening === 'incomplete'
            || in_array('unavailable', $bots, true);
        $warning = $unknown || $opening === 'unknown' || in_array('unknown', $bots, true)
            || in_array('partially_degraded', $bots, true);

        return [
            'checked_at' => $now->timestamp,
            'state' => $critical ? 'incident' : ($warning ? 'warning' : 'ok'),
            'summary_problems' => $summaryProblems,
            'oks_problems' => $oksProblems,
            'opening' => $opening,
            'bots' => $bots,
            'coverage_complete' => ! $unknown,
        ];
    }
}
