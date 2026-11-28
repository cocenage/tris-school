<?php

use App\Models\DayOffRequest;
use App\Models\DayOffRequestDay;
use App\Models\FeedbackSuggestion;
use App\Models\InventoryRequest;
use App\Models\InventoryRequestLine;
use App\Models\SalaryQuestion;
use App\Models\SalaryQuestionDecision;
use App\Models\ScheduleQuestion;
use App\Models\VacationRequest;
use App\Models\VacationRequestDay;
use App\Services\Forms\RequestLifecycle;
use Illuminate\Database\Eloquent\Collection;

function lifecycleRecord(string $model, array $attributes = [])
{
    return (new $model)->forceFill($attributes + ['created_at' => '2026-11-28 09:00:00']);
}

it('does not confuse a first answer with a resolution', function () {
    $request = lifecycleRecord(SalaryQuestion::class, [
        'status' => 'in_progress', 'answered_at' => '2026-11-28 10:00:00',
    ])->setRelation('decisions', new Collection([
        lifecycleRecord(SalaryQuestionDecision::class, [
            'status' => 'in_progress', 'version' => 1, 'created_at' => '2026-11-28 10:00:00',
        ]),
    ]));
    $result = app(RequestLifecycle::class)->describe($request, 'salary');
    expect($result['stage'])->toBe('in_progress')
        ->and($result['completed'])->toBeFalse()
        ->and($result['first_response_at']->format('H:i'))->toBe('10:00')
        ->and($result['started_at']->format('H:i'))->toBe('10:00')
        ->and($result['resolved_at'])->toBeNull()
        ->and($result['resolution'])->toBeNull();

    $request->forceFill(['status' => 'rejected', 'answered_at' => '2026-11-28 13:00:00']);
    $request->decisions->push(lifecycleRecord(SalaryQuestionDecision::class, [
        'status' => 'rejected', 'version' => 2, 'reviewer_id' => 7, 'created_at' => '2026-11-28 13:00:00',
    ]));
    $result = app(RequestLifecycle::class)->describe($request, 'salary');
    expect($result['completed'])->toBeTrue()
        ->and($result['resolution'])->toBe('negative')
        ->and($result['resolved_by'])->toBe(7)
        ->and($result['first_response_at']->format('H:i'))->toBe('10:00')
        ->and($result['resolved_at']->format('H:i'))->toBe('13:00');
    $summary = app(RequestLifecycle::class)->summarize(collect([$result]));
    expect($summary['completed'])->toBe(1)
        ->and($summary['outcomes']['negative'])->toBe(1)
        ->and($summary['first_response']['minutes'])->toBe(60)
        ->and($summary['resolution_time']['minutes'])->toBe(240);
});

it('recovers the last date from reviewed days only when all dates are decided', function (string $model, string $rowModel, string $kind) {
    $first = lifecycleRecord($rowModel, ['status' => 'approved', 'reviewed_at' => '2026-11-28 10:00:00', 'reviewed_by' => 3]);
    $second = lifecycleRecord($rowModel, ['status' => 'pending']);
    $request = lifecycleRecord($model, ['status' => 'partially_approved'])
        ->setRelation('days', new Collection([$first, $second]));
    $result = app(RequestLifecycle::class)->describe($request, $kind);
    expect($result['completed'])->toBeFalse()
        ->and($result['resolved_at'])->toBeNull()
        ->and($result['stage'])->toBe('in_progress');

    $second->forceFill(['status' => 'rejected', 'reviewed_at' => '2026-11-28 12:30:00', 'reviewed_by' => 4]);
    $result = app(RequestLifecycle::class)->describe($request, $kind);
    expect($result['completed'])->toBeTrue()
        ->and($result['resolution'])->toBe('partial')
        ->and($result['resolved_at']->format('H:i'))->toBe('12:30')
        ->and($result['resolved_by'])->toBe(4)
        ->and($result['first_response_at'])->toBeNull();

    $second->forceFill(['reviewed_at' => null]);
    expect(app(RequestLifecycle::class)->describe($request, $kind)['resolved_at'])->toBeNull();
})->with([
    [DayOffRequest::class, DayOffRequestDay::class, 'day_off'],
    [VacationRequest::class, VacationRequestDay::class, 'vacation'],
]);

it('distinguishes inventory approval from physical issuance', function () {
    $line = lifecycleRecord(InventoryRequestLine::class, ['status' => 'approved', 'requested_qty' => 2, 'approved_qty' => 2]);
    $request = lifecycleRecord(InventoryRequest::class, [
        'status' => 'approved', 'telegram_review_version' => 1,
        'processed_at' => '2026-11-28 11:00:00', 'answered_at' => '2026-11-28 11:00:00',
    ])->setRelation('lines', new Collection([$line]));
    $result = app(RequestLifecycle::class)->describe($request, 'inventory');
    expect($result['label'])->toBe('Инвентарь согласован')
        ->and($result['completed'])->toBeTrue()
        ->and($result['first_response_at']->format('H:i'))->toBe('11:00');

    $line->forceFill(['status' => 'issued', 'issued_qty' => 2]);
    $request->forceFill(['status' => 'issued']);
    expect(app(RequestLifecycle::class)->describe($request, 'inventory')['label'])->toBe('Инвентарь выдан');
});

it('counts feedback review separately and never invents unknown timestamps', function () {
    $feedback = lifecycleRecord(FeedbackSuggestion::class, ['status' => 'reviewed'])
        ->setRelation('decisions', new Collection());
    $schedule = lifecycleRecord(ScheduleQuestion::class, [
        'status' => 'approved', 'reviewed_at' => '2026-11-28 12:00:00',
    ])->setRelation('decisions', new Collection());
    $service = app(RequestLifecycle::class);
    $reviewed = $service->describe($feedback, 'feedback');
    $approved = $service->describe($schedule, 'schedule');
    expect($reviewed['resolution'])->toBe('reviewed')
        ->and($reviewed['resolved_at'])->toBeNull()
        ->and($approved['first_response_at'])->toBeNull();
    $summary = $service->summarize(collect([$reviewed, $approved]));
    expect($summary['received'])->toBe(2)
        ->and($summary['completed'])->toBe(2)
        ->and($summary['resolution_time']['count'])->toBe(1)
        ->and($summary['first_response']['count'])->toBe(0)
        ->and($summary['first_response']['minutes'])->toBeNull();
});
