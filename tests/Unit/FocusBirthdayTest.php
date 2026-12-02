<?php

use App\Models\User;
use App\Services\Pulse\FocusBirthday;
use Carbon\CarbonImmutable;

uses(\Tests\TestCase::class);

it('celebrates only the signed-in employee on their birthday in Rome', function () {
    $user = new User(['birthday' => '1990-12-02']);
    $user->id = 10;
    $before = CarbonImmutable::parse('2026-12-01 22:59:59', 'UTC');
    $start = $before->addSecond();
    $end = CarbonImmutable::parse('2026-12-02 23:00:00', 'UTC');

    expect(FocusBirthday::key($user, $before))->toBeNull()
        ->and(FocusBirthday::key($user, $end))->toBeNull()
        ->and(FocusBirthday::key($user, $start))->toBeString()
        ->and(FocusBirthday::key($user, $start->addHour()))->toBe(FocusBirthday::key($user, $start))
        ->and(FocusBirthday::key($user, $start->addYear()))->not->toBe(FocusBirthday::key($user, $start));

    $other = new User(['birthday' => '1990-12-02']);
    $other->id = 11;
    expect(FocusBirthday::key($other, $start))->not->toBe(FocusBirthday::key($user, $start))
        ->and(FocusBirthday::key(new User, $start))->toBeNull();
});
