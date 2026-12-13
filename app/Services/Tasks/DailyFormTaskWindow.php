<?php

namespace App\Services\Tasks;

use Carbon\CarbonImmutable;

/** The date belongs to the form, not to the day the reminder is displayed. */
final class DailyFormTaskWindow
{
    public static function opensAt(string $kind, string $date, ?string $start): CarbonImmutable
    {
        $day = CarbonImmutable::parse($date, 'Europe/Rome')->startOfDay();
        if ($kind === DailyTaskSettings::PLAN) {
            $day = $day->subDay();
        }
        $time = is_string($start) && preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d$/D', $start) ? $start : '00:00';

        return $day->setTimeFromTimeString($time);
    }

    public static function expiresAt(string $kind, string $date): CarbonImmutable
    {
        $day = CarbonImmutable::parse($date, 'Europe/Rome')->startOfDay();

        return ($kind === DailyTaskSettings::CLOSE ? $day->addDay() : $day)->setHour(9);
    }

    public static function state(string $kind, string $date, CarbonImmutable $now, bool $submitted, bool $skipped = false): string
    {
        if ($submitted) {
            return 'completed';
        }
        if ($now->gte(self::expiresAt($kind, $date))) {
            return 'expired';
        }

        return $skipped ? 'skipped' : 'active';
    }

    public static function subtitle(string $kind, string $date, CarbonImmutable $now): string
    {
        $local = $now->setTimezone('Europe/Rome')->startOfDay();
        if ($date === $local->toDateString()) {
            return $kind === DailyTaskSettings::PLAN ? 'На сегодня' : 'За сегодня';
        }
        if ($kind === DailyTaskSettings::PLAN && $date === $local->addDay()->toDateString()) {
            return 'На завтра';
        }
        if ($kind === DailyTaskSettings::CLOSE && $date === $local->subDay()->toDateString()) {
            return 'За вчера';
        }

        return CarbonImmutable::parse($date, 'Europe/Rome')->locale('ru')->translatedFormat('j F');
    }
}
