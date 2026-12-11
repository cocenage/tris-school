<?php

uses(Tests\TestCase::class);

use App\Models\Task;

it('normalizes task types and preserves ordinary legacy tasks', function () {
    expect((new Task)->taskType())->toBe('general')
        ->and((new Task(['type' => 'cleaning']))->typeLabel())->toBe('Уборка')
        ->and((new Task(['type' => 'coaching']))->taskType())->toBe('coaching')
        ->and((new Task(['type' => 'shift_plan']))->taskType())->toBe('general')
        ->and((new Task(['type' => null]))->taskType())->toBe('general');
});

it('labels apartment work by the authorized apartment rather than the stored district title', function (): void {
    config(['services.telegram.digest_districts' => ['navigli' => ['label' => 'Navigli']]]);
    $apartment = new \App\Models\Apartment(['name' => 'Milano 24', 'address' => 'Via Demo 24', 'district' => 'navigli']);
    $apartment->id = 7;

    foreach (['cleaning', 'control'] as $type) {
        $task = new \App\Models\Task(['type' => $type, 'title' => 'Работа · Navigli', 'apartment_id' => 7]);
        expect($task->plannerTitle($apartment))->toBe('Milano 24')
            ->and($task->plannerTitle(null, 'Имя из доступного каталога'))->toBe('Имя из доступного каталога')
            ->and($task->plannerTitle())->toBe('Работа · Navigli');
        $apartment->id = 8;
        expect($task->plannerTitle($apartment))->toBe('Работа · Navigli');
        $apartment->id = 7;
    }

    $ordinary = new \App\Models\Task(['type' => 'general', 'title' => 'Проверить остатки', 'apartment_id' => 7]);
    expect($ordinary->plannerTitle($apartment))->toBe('Проверить остатки');
    $unlinked = new \App\Models\Task(['type' => 'cleaning', 'title' => 'Без привязки']);
    expect($unlinked->plannerTitle($apartment))->toBe('Без привязки');

    $apartment->name = 'Navigli';
    expect($apartment->workLabel())->toBe('Via Demo 24');
    $apartment->name = ' ';
    expect($apartment->workLabel())->toBe('Via Demo 24');
    $apartment->address = null;
    expect($apartment->workLabel())->toBe('Navigli');
});
