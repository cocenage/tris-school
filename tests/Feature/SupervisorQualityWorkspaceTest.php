<?php

use App\Models\Apartment;
use App\Models\ControlResponse;
use App\Models\User;
use App\Services\Analytics\SupervisorQualityWorkspace;
use Carbon\CarbonImmutable;

function workspaceQualityControl(int $id, User $employee, string $date, string $zone, bool $repeat = false, bool $recheck = false, string $status = 'sent'): ControlResponse
{
    $record = new ControlResponse([
        'cleaner_id' => $employee->id,
        'apartment_id' => 1,
        'result_zone' => $zone,
        'status' => $status,
        'schema_snapshot' => [[
            'title' => 'Кухня',
            'items' => [[
                'question' => 'Чистая раковина?',
                'answer_options_scored' => [['label' => 'Да', 'points' => 2], ['label' => 'Нет', 'points' => 0]],
            ]],
        ]],
        'responses' => [[['selected' => $zone === 'green' ? 'option_0' : 'option_1', 'corrective' => ['repeats' => $repeat, 'recheck' => $recheck]]]],
    ]);
    $record->id = $id;
    $record->report_date = $date;
    $record->setRelation('cleaner', $employee);
    $record->setRelation('apartment', new Apartment(['name' => 'Тестовая квартира']));

    return $record;
}

it('uses actual flags, excludes drafts, and suppresses older and already coached candidates', function () {
    $actor = new User(['role' => 'supervisor', 'status' => 'approved', 'is_active' => true]);
    $actor->id = 10;
    $this->actingAs($actor);
    $employees = collect([1, 2, 3])->mapWithKeys(function (int $id): array {
        $employee = new User(['name' => 'Cleaner '.$id, 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
        $employee->id = $id;

        return [$id => $employee];
    });
    $rows = collect([
        workspaceQualityControl(1, $employees[1], '2026-12-01', 'red', true, true),
        workspaceQualityControl(2, $employees[1], '2026-12-02', 'green'),
        workspaceQualityControl(3, $employees[2], '2026-12-02', 'red', true),
        workspaceQualityControl(4, $employees[3], '2026-12-02', 'red'),
        workspaceQualityControl(5, $employees[3], '2026-12-03', 'red', true, true, 'draft'),
    ]);

    $result = SupervisorQualityWorkspace::summarize($rows, ['2:3'], true, $actor);
    expect($result['coaching_count'])->toBe(1)
        ->and($result['coaching'][0]['coaching_url'])->toBe(route('page-coachings.create', ['control_response' => 4]))
        ->and($result['repeat_count'])->toBe(2)
        ->and($result['recheck_count'])->toBe(1)
        ->and($result['flagged_controls'])->toBe(2)
        ->and($result['apartments'][0]['red'])->toBe(3)
        ->and($result['apartments'][0]['total'])->toBe(4);

    expect(SupervisorQualityWorkspace::summarize($rows, [], false, $actor)['coaching_count'])->toBe(0);
});

it('denies the quality snapshot outside the supervisor panel', function () {
    $viewer = new User(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $this->actingAs($viewer);
    \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

    expect(fn () => app(SupervisorQualityWorkspace::class)->snapshot($viewer, CarbonImmutable::parse('2026-12-03')))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
});
