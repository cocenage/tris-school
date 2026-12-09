<?php

use App\Models\User;
use App\Services\Pulse\PulseService;
use App\Services\RolePreviewContext;

it('returns only the signed-in user snapshot and disables HTTP caching', function () {
    $user = new User(['name' => 'Коке', 'role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $user->id = 1;
    $this->mock(PulseService::class, function ($mock) use ($user): void {
        $mock->shouldReceive('snapshot')->once()->with($user, \Mockery::on(fn ($now) => $now instanceof \Carbon\CarbonImmutable && $now->getTimezone()->getName() === 'Europe/Rome'))->andReturn(['segments' => [], 'schema_version' => 1]);
    });
    $this->actingAs($user)->getJson('/focus/pulse?user_id=999')
        ->assertOk()->assertJsonPath('schema_version', 1)->assertHeader('Cache-Control', 'no-store, private');
});

it('denies inactive accounts and role previews before collecting context', function () {
    $user = new User(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $user->id = 1;
    $this->actingAs($user)->withSession([RolePreviewContext::SESSION_KEY => 'cleaner'])
        ->getJson('/focus/pulse')->assertForbidden();
    $user->is_active = false;
    $this->getJson('/focus/pulse')->assertForbidden();
});

it('does not expose operational status to cleaners or supervisors', function () {
    foreach (['cleaner', 'supervisor'] as $role) {
        $user = new User(['role' => $role, 'status' => 'approved', 'is_active' => true]);
        $user->id = 1;
        $this->mock(PulseService::class, function ($mock): void {
            $mock->shouldReceive('snapshot')->once()->andReturn(['segments' => [], 'schema_version' => 1]);
        });
        $this->mock(\App\Services\Telegram\TelegramOperationsStatus::class, function ($mock): void {
            $mock->shouldNotReceive('snapshot');
        });
        $this->actingAs($user)->getJson('/focus/pulse?widget_status=1')->assertOk()->assertJsonMissingPath('widget_status');
    }
});

it('includes the operational projection only on explicit admin widget request', function () {
    $user = new User(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $user->id = 1;
    $this->mock(PulseService::class, function ($mock): void {
        $mock->shouldReceive('snapshot')->twice()->andReturn(['segments' => [], 'schema_version' => 1]);
    });
    $this->mock(\App\Services\Telegram\TelegramOperationsStatus::class, function ($mock): void {
        $mock->shouldReceive('snapshot')->once()->andReturn(['state' => 'incident', 'summary_problems' => 5]);
    });
    $this->actingAs($user)->getJson('/focus/pulse')->assertOk()->assertJsonMissingPath('widget_status');
    $this->getJson('/focus/pulse?widget_status=1')->assertOk()->assertJsonPath('widget_status.summary_problems', 5);
});
