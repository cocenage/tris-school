<?php

use App\Services\Telegram\TelegramDeliveryCenter;
use App\Services\Telegram\TelegramOperationsStatus;

it('exposes an incident and all five missed morning slots without destinations', function () {
    $this->mock(TelegramOperationsStatus::class, function ($mock) {
        $mock->shouldReceive('snapshot')->once()->andReturn([
            'state' => 'incident', 'summary_problems' => 5, 'oks_problems' => 6,
            'opening' => 'incomplete', 'bots' => ['work' => 'unavailable'],
            'coverage_complete' => true,
        ]);
    });
    $this->mock(TelegramDeliveryCenter::class, function ($mock) {
        $mock->shouldReceive('snapshot')->once()->andReturn([
            'journal_available' => true, 'source_error' => null,
            'slots' => array_map(fn ($district) => [
                'type' => 'morning_digest', 'district' => $district, 'status' => 'missed',
                'chat_id' => 'private-target',
            ], ['a', 'b', 'c', 'd', 'e']),
        ]);
    });
    $this->artisan('telegram:operations-watchdog')
        ->expectsOutputToContain('"summary_problems":5')
        ->expectsOutputToContain('"morning_districts":{"a":"missed","b":"missed","c":"missed","d":"missed","e":"missed"}')
        ->doesntExpectOutputToContain('private-target')
        ->assertExitCode(1);
});

it('does not report healthy when the delivery journal has incomplete coverage', function () {
    $this->mock(TelegramOperationsStatus::class, function ($mock) {
        $mock->shouldReceive('snapshot')->once()->andReturn([
            'state' => 'ok', 'summary_problems' => 0, 'oks_problems' => 0,
            'opening' => 'complete', 'bots' => [], 'coverage_complete' => true,
        ]);
    });
    $this->mock(TelegramDeliveryCenter::class, function ($mock) {
        $mock->shouldReceive('snapshot')->once()->andReturn([
            'journal_available' => false, 'source_error' => 'private-error', 'slots' => [],
        ]);
    });
    $this->artisan('telegram:operations-watchdog')
        ->expectsOutputToContain('"state":"warning"')
        ->expectsOutputToContain('"coverage_complete":false')
        ->doesntExpectOutputToContain('private-error')
        ->assertExitCode(2);
});

it('fails closed without leaking a snapshot exception', function () {
    $this->mock(TelegramOperationsStatus::class, function ($mock) {
        $mock->shouldReceive('snapshot')->once()->andThrow(new RuntimeException('private-secret'));
    });
    $this->artisan('telegram:operations-watchdog')
        ->expectsOutputToContain('"error":"snapshot_unavailable"')
        ->doesntExpectOutputToContain('private-secret')
        ->assertExitCode(2);
});
