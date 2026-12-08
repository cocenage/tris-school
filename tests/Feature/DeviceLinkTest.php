<?php

use App\Models\DeviceLinkRequest;
use App\Models\User;
use Tests\Support\TrisAuthTestDatabase;

beforeEach(function (): void {
    TrisAuthTestDatabase::migrate();
});

it('does not authenticate a requester just for knowing a TRIS ID', function () {
    $user = User::factory()->create(['status' => 'approved', 'is_active' => true]);
    $this->post(route('access.connect.start'), ['tris_id' => $user->tris_id])
        ->assertRedirect(route('access.connect'));
    $this->post(route('access.connect.claim'))->assertRedirect(route('access.connect'));
    $this->assertGuest();
});

it('requires ownership and the comparison code for approval', function () {
    $owner = User::factory()->create(['status' => 'approved', 'is_active' => true]);
    $other = User::factory()->create(['status' => 'approved', 'is_active' => true]);
    $link = DeviceLinkRequest::create([
        'user_id' => $owner->id, 'secret_hash' => hash('sha256', 'test-secret'),
        'comparison_code' => '123456', 'status' => 'pending', 'expires_at' => now()->addMinutes(5),
    ]);
    $this->actingAs($other)->post(route('profile.devices.decision', $link), ['decision' => 'approve', 'comparison_code' => '123456'])->assertNotFound();
    $this->actingAs($owner)->post(route('profile.devices.decision', $link), ['decision' => 'approve', 'comparison_code' => '654321'])->assertStatus(422)->assertSee('Код не совпадает');
    expect($link->fresh()->status)->toBe('pending');
    $this->actingAs($owner)->post(route('profile.devices.decision', $link), ['decision' => 'approve', 'comparison_code' => '123456'])->assertRedirect(route('profile.devices'));
    expect($link->fresh()->status)->toBe('approved');
});

it('consumes only an approved challenge bound to the requesting session', function () {
    $user = User::factory()->create(['status' => 'approved', 'is_active' => true]);
    $link = DeviceLinkRequest::create([
        'user_id' => $user->id, 'secret_hash' => hash('sha256', 'test-secret'),
        'comparison_code' => '123456', 'status' => 'approved', 'expires_at' => now()->addMinutes(5),
    ]);
    $this->withSession(['tris_device_link' => ['id' => $link->id, 'secret' => 'wrong']])
        ->post(route('access.connect.claim'))->assertRedirect(route('access.connect'));
    $this->assertGuest();
    $this->withSession(['tris_device_link' => ['id' => $link->id, 'secret' => 'test-secret']])
        ->post(route('access.connect.claim'))->assertRedirect(route('page-home'));
    $this->assertAuthenticatedAs($user);
    expect($link->fresh()->status)->toBe('consumed');
});

it('renders only the owners pending requests without revealing their codes', function () {
    $owner = User::factory()->create(['status' => 'approved', 'is_active' => true]);
    $other = User::factory()->create(['status' => 'approved', 'is_active' => true]);
    $make = fn ($user, $code) => DeviceLinkRequest::create([
        'user_id' => $user->id, 'secret_hash' => hash('sha256', $code),
        'comparison_code' => $code, 'status' => 'pending', 'expires_at' => now()->addMinutes(5),
    ]);
    $own = $make($owner, '928347');
    $foreign = $make($other, '829374');
    $this->actingAs($owner)->get(route('profile.devices'))->assertOk()
        ->assertSee('Подключённые устройства')
        ->assertSee(route('profile.devices.decision', $own), false)
        ->assertDontSee(route('profile.devices.decision', $foreign), false)
        ->assertDontSee('928347')
        ->assertDontSee('829374');
    $this->post(route('profile.devices.decision', $own), ['decision' => 'reject'])
        ->assertRedirect(route('profile.devices'));
    expect($own->fresh()->status)->toBe('rejected');
});


it('renders the same branded TRIS ID form and waiting state without exposing authentication', function () {
    $this->withoutVite();
    $this->get(route('access.connect'))->assertOk()
        ->assertSee('images/brand/tris-academy-mark.svg')->assertSee('data-state="connect"', false)
        ->assertSee('Войти по TRIS ID')
        ->assertSee('name="tris_id"', false)
        ->assertSee('pattern="[1-9][0-9]{7}"', false);
    $this->post(route('access.connect.start'), ['tris_id' => '12345678'])->assertRedirect(route('access.connect'));
    $this->get(route('access.connect'))->assertOk()
        ->assertSee('Код подтверждения')
        ->assertSee('Ожидание подтверждения')
        ->assertSee('data-auth-poll-claim', false)
        ->assertSee(route('access.connect.claim'), false);
    $this->assertGuest();
});
