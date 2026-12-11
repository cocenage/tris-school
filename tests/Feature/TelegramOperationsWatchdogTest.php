<?php

use App\Services\Telegram\TelegramDeliveryCenter;
use App\Services\Telegram\TelegramOperationsStatus;
use Illuminate\Support\Facades\Artisan;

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
    $exitCode = Artisan::call('telegram:operations-watchdog');
    $output = Artisan::output();
    fwrite(STDERR, 'WATCHDOG-DEBUG: '.$output.PHP_EOL);
    expect($output)->toContain('"summary_problems":5')
        ->toContain('"morning_districts":{"a":"missed","b":"missed","c":"missed","d":"missed","e":"missed"}')
        ->not->toContain('private-target');
    expect($exitCode)->toBe(1);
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
    $exitCode = Artisan::call('telegram:operations-watchdog');
    $output = Artisan::output();
    fwrite(STDERR, 'WATCHDOG-DEBUG: '.$output.PHP_EOL);
    expect($output)->toContain('"state":"warning"')
        ->toContain('"coverage_complete":false')
        ->not->toContain('private-error');
    expect($exitCode)->toBe(2);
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
