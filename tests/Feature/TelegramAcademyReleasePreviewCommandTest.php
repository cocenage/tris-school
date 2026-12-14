<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Tests\Support\TrisAuthTestDatabase::migrate();
    config(['services.telegram.bot_token' => 'fake-test-token']);
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 17]])]);
    $this->gif = tempnam(sys_get_temp_dir(), 'academy-release-');
    file_put_contents($this->gif, 'GIF89a');
    $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '123456789']);
    $this->cleaner = User::factory()->create(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '987654321']);
});

afterEach(function (): void {
    if (isset($this->gif) && is_file($this->gif)) unlink($this->gif);
});

it('does not send a release preview without the explicit send option', function (): void {
    $this->artisan('telegram:academy-release-preview', ['user' => $this->admin->id, 'gif' => $this->gif])->assertSuccessful();
    Http::assertNothingSent();
});

it('rejects a non-admin or a group-like identifier', function (): void {
    $this->artisan('telegram:academy-release-preview', ['user' => $this->cleaner->id, 'gif' => $this->gif, '--send' => true])->assertFailed();
    $this->artisan('telegram:academy-release-preview', ['user' => '-100123', 'gif' => $this->gif, '--send' => true])->assertFailed();
    Http::assertNothingSent();
});

it('sends one animation only to the explicitly selected administrator', function (): void {
    $capturedBody = null;
    Http::fake(['*' => function ($request) use (&$capturedBody) {
        $capturedBody = $request->body();

        return Http::response(['ok' => true, 'result' => ['message_id' => 17]]);
    }]);

    $this->artisan('telegram:academy-release-preview', ['user' => $this->admin->id, 'gif' => $this->gif, '--send' => true])->assertSuccessful();

    Http::assertSentCount(1);
    expect($capturedBody)->toContain('123456789')->not->toContain('987654321');
});
