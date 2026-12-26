<?php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Tests\Support\TrisAuthTestDatabase::migrate();
    config(['services.telegram.bot_token' => 'fake-test-token']);
    $this->telegramPayload = ['ok' => true, 'result' => ['message_id' => 17]];
    $this->telegramStatus = 200;
    Http::fake(fn () => Http::response($this->telegramPayload, $this->telegramStatus));
    $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'approved', 'is_active' => true, 'telegram_id' => '123456789']);
});

it('previews the native home link without sending by default', function (): void {
    $this->artisan('telegram:academy-app-link-preview', ['user' => $this->admin->id])
        ->expectsOutput('URL: https://academy.trisservice.eu/home')->assertSuccessful();
    Http::assertNothingSent();
});

it('sends one ordinary HTTPS URL button to the chosen administrator', function (string $page): void {
    $this->artisan('telegram:academy-app-link-preview', ['user' => $this->admin->id, '--page' => $page, '--send' => true])->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['chat_id'] === '123456789'
        && $request['reply_markup'] === ['inline_keyboard' => [[['text' => 'Открыть в Академии', 'url' => 'https://academy.trisservice.eu/'.$page]]]]);
})->with(['home', 'tasks']);

it('rejects unsupported pages, non-admins, inactive admins, pending admins and group recipients', function (): void {
    foreach ([
        ['role' => 'cleaner'],
        ['is_active' => false],
        ['status' => 'pending'],
        ['telegram_id' => '-100123'],
    ] as $index => $attributes) {
        $user = User::factory()->create(array_replace(['role' => 'admin', 'status' => 'approved', 'is_active' => true, 'telegram_id' => (string) (987654320 + $index)], $attributes));
        $this->artisan('telegram:academy-app-link-preview', ['user' => $user->id, '--send' => true])->assertFailed();
    }
    $this->artisan('telegram:academy-app-link-preview', ['user' => $this->admin->id, '--page' => 'https://example.com', '--send' => true])->assertFailed();
    $this->artisan('telegram:academy-app-link-preview', ['user' => $this->admin->id, '--page' => '../profile', '--send' => true])->assertFailed();
    Http::assertNothingSent();
});

it('reports unconfirmed delivery without issuing a second Telegram message', function (): void {
    $this->telegramPayload = ['ok' => false];
    $this->telegramStatus = 400;
    $this->artisan('telegram:academy-app-link-preview', ['user' => $this->admin->id, '--send' => true])->assertFailed();
    Http::assertSentCount(1);
});
