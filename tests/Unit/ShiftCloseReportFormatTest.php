<?php

use App\Models\User;
use App\Services\ShiftCloseService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

function completeShiftCloseAnswers(): array
{
    return collect(ShiftCloseService::QUESTIONS)->map(fn ($question) => array_key_first($question[1]))->all();
}

it('keeps reports independent by assignee and supports late night closing', function () {
    config(['shift-close.assignee_ids' => [10, 20], 'shift-close.day_boundary_hour' => 4]);
    $first = (new User)->forceFill(['id' => 10, 'role' => 'supervisor', 'is_active' => true, 'status' => 'approved']);
    $second = (new User)->forceFill(['id' => 20, 'role' => 'supervisor', 'is_active' => true, 'status' => 'approved']);
    $other = (new User)->forceFill(['id' => 30, 'role' => 'supervisor', 'is_active' => true, 'status' => 'approved']);
    $now = CarbonImmutable::parse('2026-12-07 01:52', 'Europe/Rome');
    expect(ShiftCloseService::workDate($now))->toBe('2026-12-06')
        ->and(ShiftCloseService::eligible($first, '2026-12-06', $now))->toBeTrue()
        ->and(ShiftCloseService::eligible($second, '2026-12-06', $now))->toBeTrue()
        ->and(ShiftCloseService::eligible($other, '2026-12-06', $now))->toBeFalse()
        ->and(ShiftCloseService::eligible($first, '2026-12-07', $now))->toBeFalse();
});

it('requires explicit answers and details only where needed', function () {
    $answers = completeShiftCloseAnswers();
    expect(fn () => ShiftCloseService::validated([], []))->toThrow(ValidationException::class);
    $answers['extra'] = 'added';
    $answers['problems'] = 'issue';
    expect(fn () => ShiftCloseService::validated($answers, []))->toThrow(ValidationException::class);
    [$validated, $notes] = ShiftCloseService::validated($answers, [
        'extra' => 'Квартира A + 20 минут',
        'problems' => 'Не загружено фото',
        'solutions' => 'Проверить с сотрудником',
        'paper' => 'Скрытый текст',
    ]);
    expect($validated['extra'])->toBe('added')
        ->and($notes)->not->toHaveKey('paper')
        ->and(ShiftCloseService::formatTelegram('2026-12-06', 'Супервайзер', ['Район'], $validated, $notes))
        ->toContain('Квартира A + 20 минут', '8. Предлагаемые решения: Проверить с сотрудником', '9. Покупка туалетной бумаги: Покупок не было');
});
