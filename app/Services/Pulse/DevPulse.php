<?php

namespace App\Services\Pulse;

use App\Models\User;
use Carbon\CarbonImmutable;

/** Explicit visual fixture, scoped to one local user. No operational records are fabricated. */
final class DevPulse
{
    public static function enabled(User $user): bool
    {
        if (! app()->environment('mobiledev') || config('app.url') !== 'http://127.0.0.1:8765'
            || config('database.default') !== 'sqlite' || config('database.connections.sqlite.url')) {
            return false;
        }
        $actual = config('database.connections.sqlite.database');
        $expected = storage_path('app/mobile-dev/primary.sqlite');
        return is_string($actual) && is_file($expected) && realpath($actual) === realpath($expected)
            && is_file(storage_path('app/mobile-dev/pulse-full-'.$user->id.'.flag'));
    }

    /** @param list<PulseFact> $facts @return list<PulseFact> */
    public static function extend(array $facts, User $user, CarbonImmutable $now): array
    {
        $tomorrow = $now->startOfDay()->addDay();
        $samples = [
            new PulseFact('demo:calendar', 'calendar', 2, 'Сегодня ', 'рабочий день', icon: 'calendar', expiresAt: $tomorrow),
            new PulseFact('demo:request', 'request:day_off', 3, 'Заявка на выходной ', 'одобрена', icon: 'request', expiresAt: $tomorrow),
            new PulseFact('demo:quality', 'control', 3, 'Последний контроль — ', 'без нарушений', icon: 'control', expiresAt: $tomorrow),
            new PulseFact('demo:holiday', 'holiday', 3, 'Завтра ', 'праздничный день', icon: 'holiday', expiresAt: $tomorrow),
            new PulseFact('demo:strike', 'strike', 2, 'Возможны ', 'транспортные перебои', icon: 'strike', expiresAt: $tomorrow),
            new PulseFact('demo:weather', 'weather', 3, 'В Милане ', 'дождь, +12°', icon: 'sun', expiresAt: $tomorrow),
        ];
        $kinds = array_fill_keys(array_map(fn (PulseFact $fact) => $fact->kind, $facts), true);
        foreach ($samples as $fact) {
            if (!isset($kinds[$fact->kind])) $facts[] = $fact;
        }
        if (trim((string) @file_get_contents(storage_path('app/mobile-dev/pulse-full-'.$user->id.'.flag'))) === 'compact') {
            $available = collect($facts);
            $tasks = $available->firstWhere('kind', 'tasks') ?? $available->firstWhere('kind', 'overdue');
            $request = $available->first(fn (PulseFact $fact) => str_starts_with($fact->kind, 'request:'));
            $weather = $available->firstWhere('kind', 'weather');
            return array_values(array_filter([
                new PulseFact('demo:label', 'demo', 4, '', 'Демо', suffix: ':'),
                $tasks, $request, $weather,
            ]));
        }

        // Every synthetic sentence is marked as a demo, not a real notice.
        array_unshift($facts, new PulseFact('demo:label', 'demo', 0, ' ', 'Демо-сводка', suffix: '.'));
        return $facts;
    }
}
