<?php

use App\Models\User;
use App\Services\MobilePreview;
use App\Services\NativeTelegramTokenVerifier;
use Illuminate\Support\Facades\Http;
use Tests\Support\TrisAuthTestDatabase;

beforeEach(function (): void {
    TrisAuthTestDatabase::migrate();
    config([
        'mobile_preview.enabled' => true,
        'mobile_preview.telegram_client_id' => '8702192462',
        'mobile_preview.telegram_client_secret' => 'test-only-secret',
        'mobile_preview.user_ids' => '',
    ]);
    Http::preventStrayRequests();
});

it('is disabled by default and rejects direct bearer exchanges', function () {
    config(['mobile_preview.enabled' => false]);
    $this->postJson(route('telegram.preview.start'))->assertNotFound();
    config(['mobile_preview.enabled' => true]);
    $this->postJson(route('telegram.preview.complete'), ['id_token' => 'token'])->assertForbidden();
    $this->assertGuest();
});

it('binds completion to the server generated state', function () {
    $this->mock(NativeTelegramTokenVerifier::class, fn ($mock) => $mock->shouldNotReceive('verify'));
    $start = $this->postJson(route('telegram.preview.start'))->assertOk()->json();
    expect($start['authorization_url'])->toStartWith('https://oauth.telegram.org/auth?');
    $this->postJson(route('telegram.preview.complete'), ['state' => 'wrong', 'code' => 'code'])->assertForbidden();
    $this->postJson(route('telegram.preview.complete'), ['state' => $start['state'], 'code' => 'code'])->assertForbidden();
});

it('exchanges the code using the original server PKCE verifier and admits only the selected account', function () {
    $user = User::factory()->create(['telegram_id' => '987654321', 'status' => 'approved', 'role' => 'cleaner', 'is_active' => true]);
    config(['mobile_preview.user_ids' => (string) $user->id]);
    $this->mock(NativeTelegramTokenVerifier::class, fn ($mock) => $mock->shouldReceive('verify')->once()
        ->with('verified-token', '8702192462')->andReturn(['profile' => ['telegram_id' => '987654321']]));
    Http::fake(['https://oauth.telegram.org/token' => Http::response(['id_token' => 'verified-token'])]);
    $start = $this->postJson(route('telegram.preview.start'))->assertOk()->json();
    parse_str(parse_url($start['authorization_url'], PHP_URL_QUERY), $params);
    expect($params['state'])->toBe($start['state'])->and($params['code_challenge_method'])->toBe('S256');
    $this->withSession(['tris_page_link_destination' => '/apartments/42'])
        ->postJson(route('telegram.preview.complete'), ['state' => $start['state'], 'code' => 'provider-code'])
        ->assertOk()->assertJsonPath('redirect', '/apartments/42')
        ->assertSessionHas(MobilePreview::SESSION_KEY, $user->id)
        ->assertSessionMissing('tris_page_link_destination');
    Http::assertSent(fn ($request) => $request->url() === 'https://oauth.telegram.org/token'
        && $request['code'] === 'provider-code'
        && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
    $this->assertAuthenticatedAs($user);
    expect(User::query()->count())->toBe(1);
});

it('does not create or log in an account outside the allowlist', function () {
    $this->mock(NativeTelegramTokenVerifier::class, fn ($mock) => $mock->shouldReceive('verify')->once()
        ->andReturn(['profile' => ['telegram_id' => '123456789']]));
    Http::fake(['https://oauth.telegram.org/token' => Http::response(['id_token' => 'verified-token'])]);
    $state = $this->postJson(route('telegram.preview.start'))->assertOk()->json('state');
    $this->postJson(route('telegram.preview.complete'), ['state' => $state, 'code' => 'code'])->assertForbidden();
    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
});
