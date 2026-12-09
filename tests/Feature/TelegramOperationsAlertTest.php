<?php

use App\Models\User;
use App\Services\Journal\JournalService;
use App\Services\MobilePush\FcmTransport;
use App\Services\Telegram\TelegramOperationsAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Support\TrisAuthTestDatabase;

beforeEach(function () {
    TrisAuthTestDatabase::migrate();
    (require database_path('migrations/2026_11_30_180000_create_journal_tables.php'))->up();
    (require database_path('migrations/2026_11_28_000200_create_mobile_push_tables.php'))->up();
    config(['services.telegram.operations_alerts_enabled' => true, 'mobile_push.enabled' => true]);
});

it('publishes and pushes only to the active admin and deduplicates an hour', function () {
    $now = CarbonImmutable::now('Europe/Rome');
    $admin = User::factory()->create(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $cleaner = User::factory()->create(['role' => 'cleaner', 'status' => 'approved', 'is_active' => true]);
    $disabled = User::factory()->create(['role' => 'admin', 'status' => 'approved', 'is_active' => false]);
    foreach ([$admin, $cleaner, $disabled] as $user) {
        $token = 'token-'.$user->id;
        DB::table('mobile_push_devices')->insert([
            'user_id' => $user->id, 'token_hash' => hash('sha256', $token),
            'token' => Crypt::encryptString($token), 'session_hash' => hash('sha256', 'session-'.$user->id),
            'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $this->mock(FcmTransport::class)->shouldReceive('sendNotification')->once()
        ->with('token-'.$admin->id, Mockery::type('string'), Mockery::on(fn ($payload) => $payload['data'] === ['kind' => 'tris_operations']))
        ->andReturn(['status' => 'accepted', 'error' => null]);
    $service = app(TelegramOperationsAlert::class);
    expect($service->deliver($now)['push_accepted'])->toBe(1)
        ->and($service->deliver($now)['journal'])->toBe(0)
        ->and(DB::table('journal_events')->count())->toBe(1)
        ->and((int) DB::table('journal_events')->value('user_id'))->toBe($admin->id)
        ->and(DB::table('mobile_push_notifications')->count())->toBe(1);
    $admin->update(['role' => 'cleaner']);
    expect(app(JournalService::class)->visible($admin->id)->count())->toBe(0);
});

it('retains the administrator journal notice when native push is disabled', function () {
    config(['mobile_push.enabled' => false]);
    User::factory()->create(['role' => 'admin', 'status' => 'approved', 'is_active' => true]);
    $this->mock(FcmTransport::class)->shouldNotReceive('sendNotification');
    expect(app(TelegramOperationsAlert::class)->deliver(CarbonImmutable::now())['journal'])->toBe(1)
        ->and(DB::table('mobile_push_notifications')->count())->toBe(0);
});
