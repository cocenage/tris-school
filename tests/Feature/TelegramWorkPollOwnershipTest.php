<?php

use App\Services\Telegram\TelegramUpdatePoller;

it('does not start a dedicated poll while dedicated mode is disabled', function () {
    config(['services.telegram.work_polling_enabled' => true, 'services.telegram.work_polling_systemd_enabled' => false]);
    $this->mock(TelegramUpdatePoller::class)->shouldNotReceive('poll');
    $this->artisan('telegram:work-poll', ['--supervised' => true])->assertSuccessful();
});

it('does not start competing manual polling in dedicated mode', function () {
    config(['services.telegram.work_polling_enabled' => true, 'services.telegram.work_polling_systemd_enabled' => true]);
    $this->mock(TelegramUpdatePoller::class)->shouldNotReceive('poll');
    $this->artisan('telegram:work-poll')->assertFailed();
});

it('does not run supervised polling if the Work bot is disabled', function () {
    config(['services.telegram.work_polling_enabled' => false, 'services.telegram.work_polling_systemd_enabled' => true]);
    $this->mock(TelegramUpdatePoller::class)->shouldNotReceive('poll');
    $this->artisan('telegram:work-poll', ['--supervised' => true])->assertSuccessful();
});
