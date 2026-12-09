<?php

use App\Services\Telegram\TelegramInfrastructureHealth;
use Illuminate\Support\Facades\Queue;

it('reports worker failure and checks queue depth without exposing raw output', function () {
    config(['services.telegram.work_polling_systemd_enabled' => false,
        'services.telegram.scheduled_delivery_systemd_enabled' => false,
        'queue.default' => 'redis']);
    Queue::shouldReceive('size')->with('default')->once()->andReturn(10);
    Queue::shouldReceive('size')->with('telegram')->once()->andReturn(2);
    $health = new class extends TelegramInfrastructureHealth {
        protected function run(array $arguments): ?string {
            return match ($arguments[0]) {
                'supervisorctl' => "tris-default RUNNING pid 42\ntris-telegram FATAL private-detail",
                default => str_contains(implode(' ', $arguments), '.timer')
                    ? "LoadState=loaded\nActiveState=active\nLastTriggerUSec=".date('Y-m-d H:i:s T')
                    : "LoadState=loaded\nResult=success",
            };
        }
    };
    $result = $health->snapshot();
    expect($result['state'])->toBe('incident')
        ->and($result['checks']['tris-default'])->toBe('working')
        ->and($result['checks']['tris-telegram'])->toBe('unavailable')
        ->and($result['queue_depth'])->toBe(['default' => 10, 'telegram' => 2])
        ->and(json_encode($result))->not->toContain('private-detail');
});

it('does not interpret inaccessible system services as healthy', function () {
    config(['services.telegram.work_polling_systemd_enabled' => false,
        'services.telegram.scheduled_delivery_systemd_enabled' => false,
        'queue.default' => 'sync']);
    $health = new class extends TelegramInfrastructureHealth {
        protected function run(array $arguments): ?string { return null; }
    };
    expect($health->snapshot()['state'])->toBe('warning');
});
