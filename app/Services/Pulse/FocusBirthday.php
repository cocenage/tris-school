<?php

namespace App\Services\Pulse;

use App\Models\User;
use Carbon\CarbonImmutable;

final class FocusBirthday
{
    /** A per-account, per-year celebration key; never expose the actual birth date. */
    public static function key(User $user, CarbonImmutable $now): ?string
    {
        $today = $now->setTimezone('Europe/Rome');

        if (! $user->birthday || $user->birthday->format('m-d') !== $today->format('m-d')) {
            return null;
        }

        return hash('sha256', 'focus-birthday:'.$user->getKey().':'.$today->toDateString());
    }
}
