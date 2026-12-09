<?php

use App\Services\Telegram\TelegramScheduledMessageDeliveryService;

it('does not dispatch from a competing scheduler in dedicated mode', function () {
    config(['services.telegram.scheduled_delivery_systemd_enabled' => true]);
    $this->mock(TelegramScheduledMessageDeliveryService::class)->shouldNotReceive('sendDue');
    $this->artisan('telegram:scheduled-messages-send')->assertFailed();
});

it('does not dispatch from an inactive dedicated service', function () {
    config(['services.telegram.scheduled_delivery_systemd_enabled' => false]);
    $this->mock(TelegramScheduledMessageDeliveryService::class)->shouldNotReceive('sendDue');
    $this->artisan('telegram:scheduled-messages-send', ['--supervised' => true])->assertSuccessful();
});
